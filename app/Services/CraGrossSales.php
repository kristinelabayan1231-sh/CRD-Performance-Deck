<?php

namespace App\Services;

use App\Models\CraGrossSale;
use App\Models\CvrOrderEntry;
use App\Models\MonthlyCostRow;
use App\Models\PancakeEngagement;
use App\Models\PancakeOrder;
use App\Models\User;
use App\Support\PancakeAccounts;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * CRA Gross Sales & IBSC: each CRA's Gross Sales and Net Income per month of a year, from their Actual Income card
 * (ActualIncome::month: a locked month's saved copy, a sheet month's cards, a live month's cards). A month Actual Income
 * took from the CRD Sales Report sheet keeps the figures once typed on this page (cra_gross_sales) where there are any. A CRA's month is
 * empty (null) when Actual Income has no card for them, or nothing on it (a month before Actual Income was filled from
 * orders with nothing typed). Months after the current one are empty. Each month's top seller is the CRA with the most
 * Gross Sales.
 *
 * Only a month whose Net Income is below the cap (segmentation.acb.cap, ₱250,000) counts, positive or negative. The
 * year's Net Income (a CRA's and TOTAL's) adds up only those months; Gross adds up every month. A CRA's ACB = their
 * counted Net Income × 1.4%. The leadership (segmentation.acb.leadership: AI Engineer, Supervisor, Manager, by their
 * CRD - MC position) get the department's counted Net Income (TOTAL) × their rate.
 *
 * Orders and AOV come from Pancake POS: every order on a CRA's accounts (their own and their other accounts) that
 * counts in CRA sales, canceled included, deleted left out, from the day the account was CRD's (Lhea Gatdula from
 * 2026-07-29); an order the CVR Tracker counts for another CRA is theirs. AOV = the orders' sales before Pancake's
 * discount (Shecom's amount, else Pancake's) ÷ orders, as on Order Database → CRA's Performance.
 */
class CraGrossSales
{
    public function __construct(private ActualIncome $income) {}

    /**
     * Rows: $cras (the active CRAs) and anyone else with an Actual Income card that year (a CRA who has left).
     *
     * @param  Collection<int, User>  $cras
     * @return array{months: list<CarbonImmutable>, rows: Collection<int, User>, top: array<int, int|null>, cras: array<int, array{months: array<int, array{gross: float, net: float}|null>, year: array{gross: float, net: float}|null}>, counted: array<int, array<int, bool>>, acb: array<int, float|null>, acbTotal: float|null, leaders: list<array{name: string, title: string, rate: float, acb: float|null}>, pos: array<int, array{months: array<int, array{orders: int, sales: float}|null>, year: array{orders: int, sales: float}|null}>, posTotals: array<int, array{orders: int, sales: float}|null>, posYear: array{orders: int, sales: float}|null, totals: array<int, array{gross: float, net: float}|null>, year: array{gross: float, net: float}|null}
     */
    public function year(Collection $cras, int $year): array
    {
        $months = array_map(fn (int $month) => CarbonImmutable::create($year, $month, 1), range(1, 12));
        [$found, $carded] = $this->actualIncome($months);
        $rows = $cras->concat($carded)->unique('id')->sortBy(fn (User $user) => $user->craSortKey())->values();

        $cap = (float) config('segmentation.acb.cap');
        $cells = [];
        $counted = [];
        foreach ($rows as $cra) {
            foreach (array_keys($months) as $index) {
                $cells[$cra->id][$index] = $found[$cra->id][$index] ?? null;
                $counted[$cra->id][$index] = $cells[$cra->id][$index] !== null && $cells[$cra->id][$index]['net'] < $cap;
            }
        }

        $totals = array_map(fn (int $index) => self::add(array_column($cells, $index)), array_keys($months));
        $years = array_map(fn (int $craId) => self::yearOf($cells[$craId], $counted[$craId]), array_combine(array_keys($cells), array_keys($cells)));
        $rate = (float) config('segmentation.acb.rate');
        $acb = array_map(fn (?array $figures) => $figures === null ? null : round($figures['net'] * $rate, 2), $years);
        $filledYears = array_filter($years);
        $yearFigures = $filledYears === [] ? null : ['gross' => (float) array_sum(array_column($filledYears, 'gross')), 'net' => (float) array_sum(array_column($filledYears, 'net'))];

        // The month's top seller: the CRA with the most Gross Sales (the first in CRA order on a tie); none without any.
        $top = array_map(function (int $index) use ($cells): ?int {
            $best = null;
            foreach ($cells as $craId => $row) {
                if ($row[$index] !== null && $row[$index]['gross'] > 0 && ($best === null || $row[$index]['gross'] > $cells[$best][$index]['gross'])) {
                    $best = $craId;
                }
            }

            return $best;
        }, array_keys($months));

        $pos = $this->posOrders($rows, $year);
        $posCells = [];
        foreach ($rows as $cra) {
            $posCells[$cra->id] = ['months' => array_map(fn (int $index) => $pos[$cra->id][$index] ?? null, array_keys($months))];
            $posCells[$cra->id]['year'] = self::addOrders($posCells[$cra->id]['months']);
        }
        $posTotals = array_map(fn (int $index) => self::addOrders(array_map(fn (array $row) => $row['months'][$index], $posCells)), array_keys($months));

        return [
            'months' => $months,
            'rows' => $rows,
            'pos' => $posCells,
            'posTotals' => $posTotals,
            'posYear' => self::addOrders($posTotals),
            'cras' => array_map(fn (int $craId) => ['months' => $cells[$craId], 'year' => $years[$craId]], array_combine(array_keys($cells), array_keys($cells))),
            'counted' => $counted,
            'acb' => $acb,
            'acbTotal' => array_filter($acb, fn (?float $value) => $value !== null) === [] ? null : (float) array_sum($acb),
            'leaders' => self::leaders($yearFigures['net'] ?? null),
            'totals' => $totals,
            'top' => $top,
            'year' => $yearFigures,
        ];
    }

    /**
     * Each CRA's Gross Sales and Net Income per month from their Actual Income card (CRA id => month index => figures),
     * and the CRAs with a card that year.
     *
     * @param  list<CarbonImmutable>  $months
     * @return array{0: array<int, array<int, array{gross: float, net: float}>>, 1: Collection<int, User>}
     */
    private function actualIncome(array $months): array
    {
        $found = [];
        $cardedIds = [];
        $current = WorkingDate::realToday()->startOfMonth();
        $typed = CraGrossSale::whereYear('month', $months[0]->year)
            ->where(fn ($query) => $query->whereNotNull('gross')->orWhereNotNull('net'))->get(['month', 'user_id', 'gross', 'net']);
        foreach ($months as $index => $month) {
            if ($month->gt($current)) {
                continue;
            }
            // A month filled from orders takes a few hundred queries: kept for ten minutes, as Actual Income keeps its
            // order lines. Locked and sheet months are read straight away.
            ['fromSheet' => $fromSheet, 'cards' => $cards] = ActualIncome::isFilled($month) && ! ActualIncome::isLocked($month)
                ? Cache::remember('cra_gross_sales.actual_income.'.$month->format('Y-m'), now()->addMinutes(10), fn () => $this->cardsOf($month))
                : $this->cardsOf($month);
            // A month taken from the sheet keeps the figures typed on this page (a CRA's own Gross or Net Income).
            if ($fromSheet) {
                foreach ($typed->filter(fn (CraGrossSale $sale) => $sale->month->month === $month->month) as $sale) {
                    $cards[$sale->user_id] = [
                        'gross' => $sale->gross ?? $cards[$sale->user_id]['gross'] ?? 0.0,
                        'net' => $sale->net ?? $cards[$sale->user_id]['net'] ?? 0.0,
                    ];
                }
            }
            foreach ($cards as $craId => $figures) {
                $found[$craId][$index] = $figures;
                $cardedIds[$craId] = true;
            }
        }
        $carded = User::whereIn('id', array_keys($cardedIds))->get();

        return [$found, $carded];
    }

    /**
     * Each CRA's Gross Sales and Net Income on their Actual Income card for $month (CRA id => figures): only CRAs whose
     * card has figures (a sheet or locked month, a month filled from orders, or something typed on it).
     *
     * @return array{fromSheet: bool, cards: array<int, array{gross: float, net: float}>}
     */
    private function cardsOf(CarbonImmutable $month): array
    {
        $data = $this->income->month(LeadGenerator::crasOfMonth($month), $month);
        $cards = [];
        foreach ($data['shown'] as $cra) {
            $card = $data['cras'][$cra->id] ?? null;
            $hasFigures = $data['fromSheet'] || ActualIncome::isFilled($month) || ($data['typed']['cras'][$cra->id] ?? []) !== [];
            if ($card !== null && $hasFigures) {
                $cards[$cra->id] = ['gross' => (float) ($card['gross'] ?? 0), 'net' => (float) ($card['net_income'] ?? 0)];
            }
        }

        return ['fromSheet' => (bool) $data['fromSheet'], 'cards' => $cards];
    }

    /**
     * A CRA's year: Gross of every month, Net Income of the counted months only; null without any month.
     *
     * @param  array<int, array{gross: float, net: float}|null>  $cells
     * @param  array<int, bool>  $counted
     * @return array{gross: float, net: float}|null
     */
    private static function yearOf(array $cells, array $counted): ?array
    {
        $filled = array_filter($cells);
        if ($filled === []) {
            return null;
        }

        return [
            'gross' => (float) array_sum(array_column($filled, 'gross')),
            'net' => (float) array_sum(array_map(fn (int $index) => $filled[$index]['net'], array_keys(array_filter(array_intersect_key($counted, $filled))))),
        ];
    }

    /**
     * The leadership's ACB from the department's counted Net Income: each one's name (their CRD - MC row), title, rate
     * and ACB (null without any counted month).
     *
     * @return list<array{name: string, title: string, rate: float, acb: float|null}>
     */
    private static function leaders(?float $departmentNet): array
    {
        $people = MonthlyCostRow::where('month', MonthlyCostRow::monthFor(now(config('segmentation.timezone'))))
            ->orderBy('sort_order')->orderBy('id')->get(['position', 'name'])
            ->keyBy(fn (MonthlyCostRow $row) => mb_strtolower(trim((string) $row->position)));

        return array_map(function (array $leader) use ($people, $departmentNet): array {
            $rate = (float) $leader['rate'];
            foreach ($leader['tiers'] ?? [] as $from => $tierRate) {
                if ($departmentNet !== null && $departmentNet >= $from) {
                    $rate = max($rate, (float) $tierRate);
                }
            }

            return [
                'name' => (string) ($people[mb_strtolower(trim($leader['position']))]->name ?? $leader['title']),
                'title' => $leader['title'],
                'rate' => $rate,
                'acb' => $departmentNet === null ? null : round($departmentNet * $rate, 2),
            ];
        }, config('segmentation.acb.leadership'));
    }

    /**
     * Each CRA's Pancake POS orders and their sales per month of the year: CRA id => month index (0 = January) =>
     * orders and sales.
     *
     * @param  Collection<int, User>  $cras
     * @return array<int, array<int, array{orders: int, sales: float}>>
     */
    private function posOrders(Collection $cras, int $year): array
    {
        $craBySeller = PancakeAccounts::craBySeller($cras->filter(fn (User $cra) => filled($cra->pancake_name))->values());
        if ($craBySeller->isEmpty()) {
            return [];
        }

        $sales = PancakeOrder::SALES_SQL;
        $orders = fn () => PancakeAccounts::whereSoldAsCrd(PancakeOrder::query()->crdSales())
            ->where('ordered_on', '>=', $year.'-01-01')->where('ordered_on', '<', ($year + 1).'-01-01')
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', CraPerformance::DELETED));
        // Orders the CVR Tracker counts for another CRA are that CRA's (as on Order Database → CRA's Performance).
        $claimed = CvrOrderEntry::claimedAccounts();
        $claimedIds = array_map('strval', array_keys($claimed));

        $found = [];
        $count = function (?string $sellerKey, string $day, int $orderCount, float $amount) use (&$found, $craBySeller): void {
            $cra = $craBySeller[$sellerKey] ?? null;
            if ($cra === null) {
                return;
            }
            $index = (int) substr($day, 5, 2) - 1;
            $found[$cra->id][$index]['orders'] = ($found[$cra->id][$index]['orders'] ?? 0) + $orderCount;
            $found[$cra->id][$index]['sales'] = ($found[$cra->id][$index]['sales'] ?? 0.0) + $amount;
        };

        $orders()->whereIn('seller_name', $this->sellerNames($craBySeller->keys()->all()))
            ->when($claimedIds !== [], fn ($query) => $query->whereNotIn('pancake_order_id', $claimedIds))
            ->toBase()->selectRaw("seller_name, ordered_on, count(*) as order_count, sum({$sales}) as sales")
            ->groupBy('seller_name', 'ordered_on')->get()
            ->each(fn (object $row) => $count(PancakeEngagement::staffKey($row->seller_name), (string) $row->ordered_on, (int) $row->order_count, (float) $row->sales));

        foreach (array_chunk($claimedIds, 1000) as $chunk) {
            $orders()->whereIn('pancake_order_id', $chunk)->toBase()
                ->selectRaw("pancake_order_id, ordered_on, {$sales} as sales")->get()
                ->each(fn (object $row) => $count($claimed[$row->pancake_order_id] ?? null, (string) $row->ordered_on, 1, (float) $row->sales));
        }

        return $found;
    }

    /**
     * The seller names saved on orders that match these staff keys (seller names are saved as Pancake sends them).
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function sellerNames(array $keys): array
    {
        return PancakeOrder::query()->whereNotNull('seller_name')->distinct()->pluck('seller_name')
            ->filter(fn (string $name) => in_array(PancakeEngagement::staffKey($name), $keys, true))
            ->values()->all();
    }

    /**
     * Add up months' POS orders; null when none have any.
     *
     * @param  array<int, array{orders: int, sales: float}|null>  $cells
     * @return array{orders: int, sales: float}|null
     */
    private static function addOrders(array $cells): ?array
    {
        $filled = array_filter($cells);

        return $filled === [] ? null : [
            'orders' => (int) array_sum(array_column($filled, 'orders')),
            'sales' => (float) array_sum(array_column($filled, 'sales')),
        ];
    }

    /**
     * Add up the cells that have figures; null when none do.
     *
     * @param  array<int, array{gross: float, net: float}|null>  $cells
     * @return array{gross: float, net: float}|null
     */
    private static function add(array $cells): ?array
    {
        $filled = array_filter($cells);

        return $filled === [] ? null : [
            'gross' => array_sum(array_column($filled, 'gross')),
            'net' => array_sum(array_column($filled, 'net')),
        ];
    }
}
