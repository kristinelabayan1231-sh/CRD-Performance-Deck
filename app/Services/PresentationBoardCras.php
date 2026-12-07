<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\PancakeOrder;
use App\Models\User;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Presentation Board → CRA performance: each CRA's year so far, kept as its own snapshot so a failure here never costs
 * the board its figures.
 *
 * Gross sales and orders = the board's Sales: every CRA order but deleted ones (ConversionBreakdown::craOrders()), so AOV =
 * gross ÷ orders as the board's. NI = the Daily I.S. CRA card's NET INCOME, from NI_FROM on. Capacity to convert a day =
 * customers she converted a day (each once a day, on days she converted any; Segmentation / Broadcast / untagged by the
 * order's CVR Tracker type) out of her leads a day (her tracker list's leads, or an exclusive CRA's new leads), with Pancake
 * engagements a day for context. High AOV and VIP = the customers assigned to the CRA now (Customer Database), so they follow no month.
 * Exclusive = each exclusive CRA's months as the Exclusive Leads Dashboard counts them, kept here because working them
 * out inside the page view ran past the time and memory limits on the live server.
 */
class PresentationBoardCras
{
    public const CACHE_KEY = 'presentation-board.cras';

    /** The first month with a Daily I.S. worth showing. */
    public const NI_FROM = '2026-11';

    public function __construct(
        private SegmentationProductivity $productivity,
        private DailyIncomeStatement $statement,
        private HighValueCustomers $highValue,
        private ExclusiveLeads $exclusive,
    ) {}

    /**
     * The last snapshot; null until the first one is taken (presentation-board:refresh-cras).
     *
     * @return array{months: array<string, array<int, array{gross: float, orders: int, converted: int, leads: int, lead_days: int, engagements: int, ni: ?float}>>, high_value: array<int, array{high_aov: int, vip: int}>}|null
     */
    public function snapshot(): ?array
    {
        return Cache::get(self::CACHE_KEY);
    }

    /**
     * Take the snapshot again.
     *
     * @return array{months: array<string, array<int, array{gross: float, orders: int, converted: int, leads: int, lead_days: int, engagements: int, ni: ?float}>>, high_value: array<int, array{high_aov: int, vip: int}>}
     */
    public function refresh(): array
    {
        $snapshot = $this->build(WorkingDate::realToday());
        Cache::forever(self::CACHE_KEY, $snapshot);

        return $snapshot;
    }

    /**
     * The year up to $today.
     *
     * @return array{months: array<string, array<int, array{gross: float, orders: int, converted: int, leads: int, lead_days: int, engagements: int, ni: ?float}>>, high_value: array<int, array{high_aov: int, vip: int}>}
     */
    public function build(CarbonImmutable $today): array
    {
        $months = [];
        // Exclusive CRAs' months, worked out once: their leads a day are the new leads their lists got.
        $exclusive = $this->exclusiveMonths($today);

        for ($start = $today->startOfYear(); $start->lessThanOrEqualTo($today); $start = $start->addMonth()) {
            $end = $start->endOfMonth()->startOfDay()->min($today);
            $key = $start->format('Y-m');
            // The CRAs who worked that month: one who left still counts for the months they sold, as on the board.
            $cras = LeadGenerator::crasBetween($start, $end);
            $accounts = ConversionBreakdown::accounts($cras);
            $months[$key] = $cras->mapWithKeys(fn (User $cra) => [$cra->id => ['gross' => 0.0, 'orders' => 0, 'ni' => null]])->all();

            // Capacity to convert: the customers she converted each day, by the order's CVR Tracker type.
            $customers = [];
            if ($accounts->isNotEmpty()) {
                foreach (ConversionBreakdown::craOrders($accounts, $start, $end)->cursor() as $order) {
                    $craId = ConversionBreakdown::craFor($order, $accounts);
                    if (isset($months[$key][$craId])) {
                        $months[$key][$craId]['gross'] += $order->sales();
                        $months[$key][$craId]['orders']++;
                        $type = match ($order->counted_type) {
                            PancakeOrder::SEGMENTATION => 'sc', PancakeOrder::BROADCAST => 'bc', default => 'untagged'
                        };
                        // Customers converted: each customer once a day, by the order's type.
                        $customers[$craId][$order->ordered_on->toDateString()][$type][(string) ($order->phone_key ?: 'order:'.$order->pancake_order_id)] = true;
                    }
                }
            }
            // Leads a day: the leads on her tracker list (lead days paired with the month), or for an exclusive CRA the new
            // leads her lists got (each lead once).
            $leadFrom = WorkingDate::leadDayFor($start)->toDateString();
            $leadTo = WorkingDate::leadDayFor($end)->toDateString();
            $listed = DB::table('leads')->whereIn('assigned_to', $cras->pluck('id'))->where('order_id', 'not like', Lead::POS_PREFIX.'%')
                ->whereBetween('listed_on', [$leadFrom, $leadTo])
                ->selectRaw('assigned_to, count(*) as n, count(distinct date(listed_on)) as d')->groupBy('assigned_to')->get()->keyBy('assigned_to');
            $departed = DB::table('lead_moves')->whereIn('assigned_to', $cras->pluck('id'))->whereBetween('listed_on', [$leadFrom, $leadTo])
                ->selectRaw('assigned_to, count(*) as n')->groupBy('assigned_to')->pluck('n', 'assigned_to');
            foreach ($cras as $cra) {
                $byDay = $customers[$cra->id] ?? [];
                $months[$key][$cra->id]['converted'] = array_sum(array_map(fn (array $types) => count(array_replace([], ...array_values($types))), $byDay));
                foreach (['sc', 'bc', 'untagged'] as $type) {
                    $months[$key][$cra->id]['converted_'.$type] = array_sum(array_map(fn (array $types) => count($types[$type] ?? []), $byDay));
                }
                $months[$key][$cra->id]['converted_days'] = count($byDay);
                if (isset($exclusive[$cra->id][$key])) {
                    $figures = $exclusive[$cra->id][$key]['figures'];
                    $months[$key][$cra->id]['leads'] = $figures['actual']['unique_leads'];
                    $months[$key][$cra->id]['lead_days'] = count(array_filter($figures['days'], fn (array $day) => $day['new'] > 0));
                } else {
                    $months[$key][$cra->id]['leads'] = (int) ($listed[$cra->id]->n ?? 0) + (int) ($departed[$cra->id] ?? 0);
                    $months[$key][$cra->id]['lead_days'] = (int) ($listed[$cra->id]->d ?? 0);
                }
            }

            // Pancake engagements on her accounts (Pancake's Customer engagement report), shown beside capacity for context.
            $chats = $this->productivity->chatsPerDay($cras, $start, $end);
            foreach ($cras as $cra) {
                $months[$key][$cra->id]['engagements'] = array_sum($chats[$cra->id] ?? []);
                $months[$key][$cra->id]['engagement_days'] = count(array_filter($chats[$cra->id] ?? []));
            }

            if ($key >= self::NI_FROM) {
                foreach ($this->statement->netIncome($cras, $start, $end) as $craId => $netIncome) {
                    $months[$key][$craId]['ni'] = $netIncome;
                }
            }
        }

        return ['months' => $months, 'high_value' => $this->highValueCounts(LeadGenerator::cras()), 'exclusive' => $exclusive];
    }

    /**
     * Each exclusive CRA's months of the year from their exclusive start: the Exclusive Leads Dashboard's figures and
     * their exclusive vs normal sales.
     *
     * @return array<int, array<string, array{figures: array<string, mixed>, sales: array<string, array{orders: int, gross: float}>}>> CRA id => Y-m => figures
     */
    private function exclusiveMonths(CarbonImmutable $today): array
    {
        $exclusive = [];

        foreach ($this->exclusive->cras() as $cra) {
            $start = WorkingDate::realDayFor($cra->exclusive_from)->format('Y-m');

            for ($day = $today->startOfYear(); $day->lessThanOrEqualTo($today); $day = $day->addMonth()) {
                if ($day->format('Y-m') < $start) {
                    continue;
                }

                $exclusive[$cra->id][$day->format('Y-m')] = [
                    'figures' => $this->exclusive->month($cra, $day),
                    'sales' => $this->exclusive->salesSplit($cra, $day, $day->endOfMonth()->startOfDay()->min($today)),
                ];
            }
        }

        return $exclusive;
    }

    /**
     * The figures for months $from–$to (Y-m), highest gross first. A snapshot from before orders were kept has none
     * (orders 0, AOV null) until the next refresh.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array{rows: list<array{user: User, rank: int, gross: float, orders: int, aov: ?float, share: float, ni: ?float, convert_per_day: ?float, leads_per_day: ?float, segmentation_per_day: ?float, broadcast_per_day: ?float, untagged_per_day: ?float, engagements_per_day: ?float, high_aov: int, vip: int}>, gross: float, high_aov: int, vip: int}
     */
    public function range(array $snapshot, string $from, string $to): array
    {
        $months = array_filter($snapshot['months'], fn (string $month) => $month >= $from && $month <= $to, ARRAY_FILTER_USE_KEY);

        // The CRAs who worked in those months (one who left shows for the months they sold).
        $cras = LeadGenerator::crasBetween(CarbonImmutable::parse($from.'-01'), CarbonImmutable::parse($to.'-01')->endOfMonth())
            ->filter(fn (User $cra) => $cra->is_active || array_filter(array_column($months, $cra->id), fn (array $figures) => $figures['gross'] > 0 || $figures['orders'] > 0) !== []);
        $rows = $cras->map(function (User $cra) use ($months, $snapshot) {
            $figures = array_filter(array_column($months, $cra->id));
            $netIncomes = array_filter(array_column($figures, 'ni'), fn (?float $netIncome) => $netIncome !== null);
            $gross = (float) array_sum(array_column($figures, 'gross'));
            $orders = (int) array_sum(array_column($figures, 'orders'));

            return [
                'user' => $cra,
                'gross' => $gross,
                'orders' => $orders,
                'aov' => $orders ? $gross / $orders : null,
                'ni' => $netIncomes === [] ? null : (float) array_sum($netIncomes),
                // Capacity to convert: customers converted a day out of her leads a day, split as the CVR Tracker labels the orders.
                'convert_per_day' => ($convertedDays = array_sum(array_column($figures, 'converted_days'))) ? array_sum(array_column($figures, 'converted')) / $convertedDays : null,
                'leads_per_day' => ($leadDays = array_sum(array_column($figures, 'lead_days'))) ? array_sum(array_column($figures, 'leads')) / $leadDays : null,
                'segmentation_per_day' => $convertedDays ? array_sum(array_column($figures, 'converted_sc')) / $convertedDays : null,
                'broadcast_per_day' => $convertedDays ? array_sum(array_column($figures, 'converted_bc')) / $convertedDays : null,
                'untagged_per_day' => $convertedDays ? array_sum(array_column($figures, 'converted_untagged')) / $convertedDays : null,
                'engagements_per_day' => ($engagementDays = array_sum(array_column($figures, 'engagement_days'))) ? array_sum(array_column($figures, 'engagements')) / $engagementDays : null,
                'high_aov' => $snapshot['high_value'][$cra->id]['high_aov'] ?? 0,
                'vip' => $snapshot['high_value'][$cra->id]['vip'] ?? 0,
            ];
        })->sortByDesc('gross')->values();

        $gross = (float) $rows->sum('gross');

        return [
            'rows' => $rows->map(fn (array $row, int $index) => [...$row, 'rank' => $index + 1, 'share' => $gross ? $row['gross'] / $gross : 0.0])->all(),
            'gross' => $gross,
            'high_aov' => $rows->sum('high_aov'),
            'vip' => $rows->sum('vip'),
        ];
    }

    /**
     * The months each CRA started partway through: months with sales whose month before had none (she started, or came
     * back, during the month; e.g. an account that counts as CRD only from Jul 29). The snapshot's first month counts as
     * whole. A change against such a month says nothing about her growth, so the board compares with her first full
     * month instead.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<int, array<string, true>> CRA id => Y-m => true
     */
    public static function partMonths(array $snapshot): array
    {
        $parts = [];
        $before = null;

        foreach ($snapshot['months'] as $month => $figures) {
            if ($before !== null) {
                foreach ($figures as $craId => $figure) {
                    if (($figure['gross'] ?? 0) > 0 && ($before[$craId]['gross'] ?? 0) <= 0) {
                        $parts[$craId][$month] = true;
                    }
                }
            }
            $before = $figures;
        }

        return $parts;
    }

    /**
     * @param  Collection<int, User>  $cras
     * @return array<int, array{high_aov: int, vip: int}>
     */
    private function highValueCounts(Collection $cras): array
    {
        $counts = $cras->mapWithKeys(fn (User $cra) => [$cra->id => ['high_aov' => 0, 'vip' => 0]])->all();
        $customers = $this->highValue->all();
        $owners = $this->highValue->crasFor(array_map('strval', array_keys($customers)));

        foreach ($customers as $phoneKey => $customer) {
            $craId = $owners[$phoneKey] ?? null;
            if ($craId !== null && isset($counts[$craId])) {
                $counts[$craId]['high_aov'] += $customer['high_aov'] ? 1 : 0;
                $counts[$craId]['vip'] += $customer['vip'] ? 1 : 0;
            }
        }

        return $counts;
    }
}
