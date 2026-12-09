<?php

namespace App\Services;

use App\Models\User;
use App\Support\OnDuty;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Report Summary per CRA for a day, week or month to date, as in the CRD sheet.
 *
 * Orders BC / SC and Gross BC / SC are Conversion Breakdown's. Total gross = Gross BC + Gross SC.
 * Average sales per CRA = Gross BC ÷ CRAs on duty.
 * Leads and Engagement are the Daily I.S. totals (PC Report Total Inquiries / Total Engagement on the product pages),
 * added up over the days. Conv % and AOV tally with the Daily I.S. CRA card: Conv % = its orders (canceled included)
 * ÷ Engagement, AOV = its Gross Sales ÷ its orders. Net income is the Daily I.S. CRA card's NET INCOME, added up over
 * the days. I.BSC % = Net income ÷ Total gross (BC & SC). Average IBSC per CRA = Net income ÷ CRAs on duty.
 */
class ReportSummary
{
    /** How long a finished day's Quick view figures are kept. */
    public const QUICK_CACHE_MINUTES = 10;

    public function __construct(private ConversionBreakdown $breakdown, private DailyIncomeStatement $statement) {}

    /**
     * @param  Collection<int, User>  $cras
     * @return array{rows: Collection<int, array{cra: User, metrics: array<string, int|float|null>}>, total: array<string, int|float|null>, on_duty: float|null, average_sales: float|null, average_ibsc: float|null}
     */
    public function for(Collection $cras, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = $this->breakdown->days($cras, $from, $to);
        $reach = $this->statement->reach($cras, $from, $to);
        $cards = $this->statement->cardTotals($cras, $from, $to);

        $rows = $cras->map(fn (User $cra) => [
            'cra' => $cra,
            'metrics' => self::metrics(ConversionBreakdown::sum($days[$cra->id] ?? []), $reach[$cra->id], $cards[$cra->id]),
        ])->values();

        $total = self::metrics(ConversionBreakdown::sum($rows->pluck('metrics')), [
            'leads' => $rows->sum('metrics.is_leads'),
            'engagements' => $rows->sum('metrics.is_engagements'),
        ], [
            'net_income' => $rows->sum('metrics.net_income'),
            'orders' => $rows->sum('metrics.is_orders'),
            'gross' => $rows->sum('metrics.is_gross'),
        ]);
        $onDuty = OnDuty::countFor($from, $to);

        return [
            // Totals above keep every CRA; a CRA no longer active is only listed where they have activity.
            'rows' => $rows->reject(fn (array $row) => ! $row['cra']->is_active && ! self::hasActivity($row['metrics']))->values(),
            'total' => $total,
            'on_duty' => $onDuty,
            'average_sales' => $onDuty ? $total['bc_gross'] / $onDuty : null,
            'average_ibsc' => $onDuty ? $total['net_income'] / $onDuty : null,
        ];
    }

    /**
     * The team's figures for each of $dates, kept raw so days can be added up (Quick view). A day before today is
     * cached for a few minutes; today never is.
     *
     * @param  Collection<int, User>  $cras
     * @param  iterable<CarbonImmutable>  $dates
     * @return array<string, array{gross: float, orders: int, net: float, card_gross: float, card_orders: int, engagements: int}> Y-m-d => raw figures
     */
    public function quickDays(Collection $cras, iterable $dates, CarbonImmutable $today): array
    {
        $craKey = md5($cras->pluck('id')->sort()->implode(','));
        $days = [];

        foreach ($dates as $date) {
            $compute = function () use ($cras, $date): array {
                $total = $this->for($cras, $date, $date)['total'];

                return [
                    'gross' => (float) $total['gross'],
                    'orders' => (int) ($total['bc_orders'] + $total['sc_orders']),
                    'net' => (float) $total['net_income'],
                    'card_gross' => (float) $total['is_gross'],
                    'card_orders' => (int) $total['is_orders'],
                    'engagements' => (int) $total['is_engagements'],
                ];
            };
            $days[$date->toDateString()] = $date->lessThan($today)
                ? Cache::remember('report_summary.quick_day.'.$date->toDateString().'.'.$craKey, now()->addMinutes(self::QUICK_CACHE_MINUTES), $compute)
                : $compute();
        }

        return $days;
    }

    /**
     * Gross, AOV, # of orders, NET and Conversion over some of quickDays()' days, worked out as the table works them:
     * AOV = the Daily I.S. card's Gross Sales ÷ its orders, Conversion = those orders ÷ Engagement.
     *
     * @param  iterable<array{gross: float, orders: int, net: float, card_gross: float, card_orders: int, engagements: int}>  $days
     * @return array{gross: float, aov: float|null, orders: int, net: float, conv: float|null}
     */
    public static function quickFigures(iterable $days): array
    {
        $sum = ['gross' => 0.0, 'orders' => 0, 'net' => 0.0, 'card_gross' => 0.0, 'card_orders' => 0, 'engagements' => 0];
        foreach ($days as $day) {
            foreach ($sum as $key => $value) {
                $sum[$key] = $value + $day[$key];
            }
        }

        return [
            'gross' => $sum['gross'],
            'aov' => $sum['card_orders'] ? $sum['card_gross'] / $sum['card_orders'] : null,
            'orders' => $sum['orders'],
            'net' => $sum['net'],
            'conv' => $sum['engagements'] ? $sum['card_orders'] / $sum['engagements'] : null,
        ];
    }

    /**
     * Whether a row has leads, engagements, orders or sales (net income alone is a cost share, not activity).
     *
     * @param  array<string, int|float|null>  $metrics
     */
    private static function hasActivity(array $metrics): bool
    {
        return collect(['leads', 'engagements', 'orders', 'gross', 'is_leads', 'is_engagements', 'is_orders', 'is_gross'])
            ->contains(fn (string $key) => ($metrics[$key] ?? 0) != 0);
    }

    /**
     * @param  array<string, int|float|null>  $sum
     * @param  array{leads: int, engagements: int}  $reach  Daily I.S. leads and engagements
     * @param  array{net_income: float, orders: int, gross: float}  $card  Daily I.S. CRA card: NET INCOME, orders, Gross Sales
     * @return array<string, int|float|null>
     */
    private static function metrics(array $sum, array $reach, array $card): array
    {
        return [
            ...$sum,
            'is_orders' => $card['orders'],
            'is_gross' => $card['gross'],
            'aov' => $card['orders'] ? $card['gross'] / $card['orders'] : null,
            'is_leads' => $reach['leads'],
            'is_engagements' => $reach['engagements'],
            'conv' => $reach['engagements'] ? $card['orders'] / $reach['engagements'] : null,
            'net_income' => $card['net_income'],
            'ibsc' => $sum['gross'] ? $card['net_income'] / $sum['gross'] : null,
        ];
    }
}
