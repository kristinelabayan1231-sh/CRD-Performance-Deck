<?php

namespace App\Services;

use App\Models\User;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Presentation Board → CRA performance: each CRA's year so far, kept as its own snapshot so a failure here never costs
 * the board its figures.
 *
 * Gross sales = the same orders as the board's Sales (Conversion Breakdown); orders = those of them counted, so AOV =
 * gross ÷ orders as the board's. NI = the Daily I.S. CRA card's NET INCOME,
 * from NI_FROM on. Capacity a day = customers answered (Segmentation Productivity's Answered) ÷ days they answered
 * anyone. High AOV and VIP = the customers assigned to the CRA now (Customer Database), so they follow no month.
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
     * @return array{months: array<string, array<int, array{gross: float, orders: int, answered: int, answered_days: int, ni: ?float}>>, high_value: array<int, array{high_aov: int, vip: int}>}|null
     */
    public function snapshot(): ?array
    {
        return Cache::get(self::CACHE_KEY);
    }

    /**
     * Take the snapshot again.
     *
     * @return array{months: array<string, array<int, array{gross: float, orders: int, answered: int, answered_days: int, ni: ?float}>>, high_value: array<int, array{high_aov: int, vip: int}>}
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
     * @return array{months: array<string, array<int, array{gross: float, orders: int, answered: int, answered_days: int, ni: ?float}>>, high_value: array<int, array{high_aov: int, vip: int}>}
     */
    public function build(CarbonImmutable $today): array
    {
        $months = [];

        for ($start = $today->startOfYear(); $start->lessThanOrEqualTo($today); $start = $start->addMonth()) {
            $end = $start->endOfMonth()->startOfDay()->min($today);
            $key = $start->format('Y-m');
            // The CRAs who worked that month: one who left still counts for the months they sold, as on the board.
            $cras = LeadGenerator::crasBetween($start, $end);
            $accounts = ConversionBreakdown::accounts($cras);
            $months[$key] = $cras->mapWithKeys(fn (User $cra) => [$cra->id => ['gross' => 0.0, 'orders' => 0, 'answered' => 0, 'answered_days' => 0, 'ni' => null]])->all();

            if ($accounts->isNotEmpty()) {
                foreach (ConversionBreakdown::craOrders($accounts, $start, $end)->cursor() as $order) {
                    $craId = ConversionBreakdown::craFor($order, $accounts);
                    if (isset($months[$key][$craId])) {
                        $months[$key][$craId]['gross'] += $order->sales();
                        $months[$key][$craId]['orders']++;
                    }
                }
            }

            // Capacity: calls (tracker contact dates) and chats (Pancake engagements), per day anyone was answered.
            ['calls' => $calls, 'chats' => $chats] = $this->productivity->answeredBySource($cras, $start, $end);
            foreach ($cras as $cra) {
                $perDay = [];
                foreach ([$calls[$cra->id] ?? [], $chats[$cra->id] ?? []] as $source) {
                    foreach ($source as $day => $n) {
                        $perDay[$day] = ($perDay[$day] ?? 0) + $n;
                    }
                }
                $months[$key][$cra->id]['answered'] = array_sum($perDay);
                $months[$key][$cra->id]['answered_days'] = count(array_filter($perDay));
                $months[$key][$cra->id]['calls'] = array_sum($calls[$cra->id] ?? []);
                $months[$key][$cra->id]['chats'] = array_sum($chats[$cra->id] ?? []);
            }

            if ($key >= self::NI_FROM) {
                foreach ($this->statement->netIncome($cras, $start, $end) as $craId => $netIncome) {
                    $months[$key][$craId]['ni'] = $netIncome;
                }
            }
        }

        return ['months' => $months, 'high_value' => $this->highValueCounts(LeadGenerator::cras()), 'exclusive' => $this->exclusiveMonths($today)];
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
     * @return array{rows: list<array{user: User, rank: int, gross: float, orders: int, aov: ?float, share: float, ni: ?float, capacity: ?float, answered_days: int, high_aov: int, vip: int}>, gross: float, high_aov: int, vip: int}
     */
    public function range(array $snapshot, string $from, string $to): array
    {
        $months = array_filter($snapshot['months'], fn (string $month) => $month >= $from && $month <= $to, ARRAY_FILTER_USE_KEY);

        // The CRAs who worked in those months (one who left shows for the months they sold).
        $cras = LeadGenerator::crasBetween(CarbonImmutable::parse($from.'-01'), CarbonImmutable::parse($to.'-01')->endOfMonth())
            ->filter(fn (User $cra) => $cra->is_active || array_filter(array_column($months, $cra->id), fn (array $figures) => $figures['gross'] > 0 || $figures['orders'] > 0) !== []);
        $rows = $cras->map(function (User $cra) use ($months, $snapshot) {
            $figures = array_filter(array_column($months, $cra->id));
            $answered = array_sum(array_column($figures, 'answered'));
            $days = array_sum(array_column($figures, 'answered_days'));
            // A snapshot from before calls and chats were kept apart has neither until the next refresh.
            $bySource = array_key_exists('calls', reset($figures) ?: []);
            $netIncomes = array_filter(array_column($figures, 'ni'), fn (?float $netIncome) => $netIncome !== null);
            $gross = (float) array_sum(array_column($figures, 'gross'));
            $orders = (int) array_sum(array_column($figures, 'orders'));

            return [
                'user' => $cra,
                'gross' => $gross,
                'orders' => $orders,
                'aov' => $orders ? $gross / $orders : null,
                'ni' => $netIncomes === [] ? null : (float) array_sum($netIncomes),
                'capacity' => $days ? $answered / $days : null,
                'calls_per_day' => $days && $bySource ? array_sum(array_column($figures, 'calls')) / $days : null,
                'chats_per_day' => $days && $bySource ? array_sum(array_column($figures, 'chats')) / $days : null,
                'answered_days' => $days,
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
