<?php

namespace App\Services;

use App\Models\LogisticsOrder;
use App\Models\PancakeOrder;
use App\Models\PancakePage;
use App\Support\MonthWeeks;
use App\Support\PancakeAccounts;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Presentation Board: the CRD team's year so far, per day, kept as a snapshot because it reads the whole year's orders.
 *
 * Leads = customers whose est. out-of-stock date (delivered + qty × consumption days − 1) falls in the month, on a CRD
 * product and a page in Settings → Pancake Pages: one customer = one lead per month, on their first out-of-stock day.
 * CRD = sold by a CRD team account (Settings → Pancake Accounts); FSD = not yet handled by a CRA by then (no earlier CRD
 * order, no lead assigned). In both in one month, they count under CRD. Orders whose page isn't known yet are kept apart
 * as waiting until PancakePageBackfill finishes their month. Acquired leads (added) = a customer's first delivery ever, from FSD.
 * Retained (FSD) and Repeat (CRD) = those leads with a CRA order (the Orders figure's orders) 0–30 days after their
 * out-of-stock date, on the lead's day; Conversion = those plus customers not due yet who reordered early (once a month)
 * ÷ the leads due plus those customers; due_conversion_ = leads due only. Each CRA order goes to one place (ORDER_SOURCES),
 * so they add up to Orders. Within range = 0–30 days after an est. out-of-stock date: the latest FSD or CRD lead's, else
 * any delivery's (not a due lead, e.g. a page not counted). Else early = a delivery's supply still running on the order
 * day (early_days = days left on it); else late = 31+ days after their last supply ran out; else bought before without a
 * delivery on record; else no earlier order on record (records start mid-2025). Churned and for reactivation are Customer Churn's, by the end of each customer's reorder
 * window; Sales are every order (canceled too, deleted not; tagged or not, as Shecom's Retention sales) of every CRA who worked that month (one who left still counts for
 * the months they sold, as in Shecom), also split Segmentation / Broadcast by tag
 * (untagged = before the tags existed).
 * Top products splits each product's sales into main / reorder and upsell: a product the customer hasn't bought before
 * (in any earlier Pancake order, its items named as on the new order's day) on an order with one they have, filed
 * under that product as upsold on its orders.
 */
class PresentationBoard
{
    public const CACHE_KEY = 'presentation-board.snapshot';

    public const EVERY_HOURS = 2;

    /** Churned needs a tracker lead, and those start with June 2026's out-of-stock dates: their 30 days end from July. Earlier months are partial and left out of the overall churn rate. */
    public const CHURN_COMPLETE_FROM = '2026-07';

    public const OTHERS = 'Others';

    /** Days after the out-of-stock date a CRA order still counts for the lead (retained / repeat). */
    public const ORDER_WINDOW_DAYS = 30;

    /** How the Orders figure splits, by when each order came against the customer's est. out-of-stock date: figure => name. They add up to orders. */
    public const ORDER_SOURCES = [
        'orders_fsd' => 'Within range · FSD leads',
        'orders_crd' => 'Within range · CRD leads',
        'orders_within' => 'Within range · not a due lead',
        'orders_early' => 'Reordered early',
        'orders_late' => 'Reordered late',
        'orders_reorder' => 'Bought before, no supply record',
        'orders_new' => 'No earlier order on record',
    ];

    /** Marks a CRA order's line in a batch file; a delivery line starts with its customer. */
    private const ORDER_LINE = '#order';

    /** Deliveries are split into this many files, so only one file's customers are in memory at a time. */
    private const LEAD_BATCHES = 64;

    /** The figures that open a list of their customers: metric => [title, what the date means]. */
    public const LISTS = [
        'fsd_leads' => ['FSD leads', 'Est. out of stock'],
        'crd_leads' => ['CRD leads', 'Est. out of stock'],
        'fsd_waiting' => ['FSD leads waiting for page check', 'Est. out of stock'],
        'crd_waiting' => ['CRD leads waiting for page check', 'Est. out of stock'],
        'added' => ['Acquired leads from FSD', 'First delivery'],
        'added_waiting' => ['Acquired leads waiting for page check', 'First delivery'],
        'retained' => ['FSD leads who ordered through a CRA', 'CRA order'],
        'repeat' => ['CRD leads who ordered through a CRA again', 'CRA order'],
    ];

    /** @var array<string, array<string, list<string>>> metric => Y-m => "customer|order id|day", as strings because a year has about 200,000 of them */
    private array $lists = [];

    public const PERIODS = ['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly'];

    private const SUMMED = [
        'fsd_leads', 'crd_leads', 'fsd_waiting', 'crd_waiting', 'added', 'added_waiting',
        'fsd_due', 'fsd_lost', 'fsd_reactivation', 'crd_due', 'crd_lost', 'crd_reactivation', 'all_due', 'all_lost', 'all_reactivation',
        'retained', 'repeat', 'fsd_open', 'crd_open', 'fsd_late', 'crd_late', 'fsd_early', 'crd_early', 'converted', 'converted_not_due', 'orders_fsd', 'orders_crd', 'orders_within', 'orders_early', 'early_days', 'early_customers', 'orders_late', 'orders_late_fsd', 'orders_late_crd', 'orders_reorder', 'orders_new', 'gross', 'shecom_gross', 'orders', 'upsell_value', 'upsell_orders',
        'sc_gross', 'sc_orders', 'bc_gross', 'bc_orders', 'untagged_gross', 'untagged_orders',
    ];

    /** Sales by the order's tag (the CVR Tracker's Type of Order over it): figure prefix => counted_type. */
    public const SALES_TYPES = ['sc' => PancakeOrder::SEGMENTATION, 'bc' => PancakeOrder::BROADCAST, 'untagged' => PancakeOrder::UNTAGGED];

    public function __construct(
        private ProductCatalog $catalog,
        private CraProductSales $productSales,
        private CustomerChurn $churn,
        private PancakePageBackfill $backfill,
    ) {}

    /**
     * The last snapshot; null until the first one is taken (presentation-board:refresh).
     *
     * @return array<string, mixed>|null
     */
    public function snapshot(): ?array
    {
        return Cache::get(self::CACHE_KEY);
    }

    /**
     * Take the snapshot again.
     *
     * @return array<string, mixed>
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
     * @return array{built_at: string, today: string, days: array<string, array<string, int|float>>, months: array<string, array<string, mixed>>}
     */
    public function build(CarbonImmutable $today): array
    {
        $yearStart = $today->startOfYear();
        $days = [];
        for ($day = $yearStart; $day->lessThanOrEqualTo($today); $day = $day->addDay()) {
            $days[$day->toDateString()] = array_fill_keys(self::SUMMED, 0);
        }
        $months = [];
        for ($month = $yearStart; $month->lessThanOrEqualTo($today); $month = $month->addMonth()) {
            $months[$month->format('Y-m')] = [];
        }

        $this->addLeads($days, $yearStart, $today);
        $this->saveLists(['fsd_leads', 'crd_leads', 'fsd_waiting', 'crd_waiting', 'added', 'added_waiting', 'retained', 'repeat'], array_keys($months));

        foreach (array_keys($months) as $key) {
            $from = CarbonImmutable::parse($key.'-01');
            $this->addChurn($days, $from, $from->endOfMonth()->startOfDay()->min($today));
        }

        $productDays = [];
        $this->addSales($days, $productDays, $yearStart, $today);

        return ['built_at' => now()->toIso8601String(), 'today' => $today->toDateString(), 'days' => $days, 'months' => $months, 'product_days' => $productDays];
    }

    /**
     * The customers behind a figure for months $from–$to (Y-m), one row per customer per month as the figure counts them,
     * in date order: [customer, order id, day].
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public function listed(string $metric, string $from, string $to): array
    {
        $rows = [];

        for ($month = CarbonImmutable::parse($from.'-01'); $month->format('Y-m') <= $to; $month = $month->addMonth()) {
            $saved = Cache::get(self::listKey($metric, $month->format('Y-m')));
            $text = is_string($saved) ? (string) gzuncompress(base64_decode($saved)) : '';
            foreach ($text === '' ? [] : explode("\n", $text) as $row) {
                $rows[] = explode('|', $row);
            }
        }

        usort($rows, fn (array $a, array $b) => [$a[2], $a[0]] <=> [$b[2], $b[0]]);

        return $rows;
    }

    /**
     * Name, number, product and delivery of listed rows, from the order behind each.
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $rows
     * @return list<array{customer: string, order_id: string, day: string, name: string, phone: string, product: string, delivered: ?string}>
     */
    public function details(array $rows): array
    {
        $orders = array_column($rows, 1);
        $found = [];
        foreach (DB::table('leads')->whereIn('order_id', $orders)->get(['order_id', 'customer_name', 'phone_number', 'product_name', 'delivered_date']) as $row) {
            $found[$row->order_id] = [$row->customer_name, $row->phone_number, $row->product_name, $row->delivered_date];
        }
        foreach (DB::table('delivered_orders')->whereIn('order_id', $orders)->get(['order_id', 'customer_name', 'phone_number', 'product_raw', 'delivered_date']) as $row) {
            $found[$row->order_id] = [$row->customer_name, $row->phone_number, $row->product_raw, $row->delivered_date];
        }
        foreach (DB::table('logistics_orders')->whereIn('order_id', $orders)->get(['order_id', 'customer_name', 'phone_number', 'product', 'delivered_date']) as $row) {
            $found[$row->order_id] = [$row->customer_name, $row->phone_number, $row->product, $row->delivered_date];
        }

        return array_map(fn (array $row) => [
            'customer' => $row[0], 'order_id' => $row[1], 'day' => $row[2],
            'name' => (string) ($found[$row[1]][0] ?? 'Unknown'),
            'phone' => (string) ($found[$row[1]][1] ?? $row[0]),
            'product' => (string) ($found[$row[1]][2] ?? '—'),
            'delivered' => isset($found[$row[1]][3]) ? substr((string) $found[$row[1]][3], 0, 10) : null,
        ], $rows);
    }

    /**
     * Save finished lists and let go of them, so the rest of the build has the memory.
     *
     * @param  list<string>  $metrics
     * @param  list<string>  $months
     */
    private function saveLists(array $metrics, array $months): void
    {
        foreach ($metrics as $metric) {
            foreach ($months as $month) {
                Cache::forever(self::listKey($metric, $month), base64_encode(gzcompress(implode("\n", $this->lists[$metric][$month] ?? []), 6)));
                unset($this->lists[$metric][$month]);
            }
        }
    }

    private static function listKey(string $metric, string $month): string
    {
        return "presentation-board.list.{$metric}.{$month}";
    }

    /**
     * The figures for months $from–$to (Y-m) of a snapshot: a row per month and per $period, and the totals. Totals
     * add the months up, so a customer counts once per month. Products and others are products() for those months.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array{months: list<array<string, mixed>>, totals: array<string, mixed>, periods: list<array<string, mixed>>, products: list<array<string, mixed>>, others: list<array<string, mixed>>}
     */
    public function range(array $snapshot, string $from, string $to, string $period): array
    {
        $byMonth = collect($snapshot['days'])
            ->filter(fn (array $day, string $date) => substr($date, 0, 7) >= $from && substr($date, 0, 7) <= $to)
            ->groupBy(fn (array $day, string $date) => substr($date, 0, 7), preserveKeys: true);

        $months = $byMonth->map(fn (Collection $days, string $key) => [
            ...$this->summed($days),
            'key' => $key,
            'label' => CarbonImmutable::parse($key.'-01')->format('M'),
            'churn_partial' => $key < self::CHURN_COMPLETE_FROM,
        ])->values();

        $top = $this->products($snapshot, $from.'-01', CarbonImmutable::parse($to.'-01')->endOfMonth()->toDateString());

        return [
            'months' => $months->all(),
            'totals' => [
                ...$this->summed($months),
                ...$this->overallChurn($months),
                'churn_partial' => $months->contains('churn_partial', true),
            ],
            'periods' => $this->periods($byMonth, $period),
            'products' => $top['products'],
            'others' => $top['others'],
        ];
    }

    /**
     * Top products for days $from–$to (Y-m-d) of a snapshot: each product's share of gross (sales, share), value, orders
     * and qty, its upsell_ figures (value, orders and qty sold as an upsell) and upsold (the upsells on its orders,
     * biggest first) with their upsold_value; others = what Others holds; and the dates' gross and upsell totals.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array{from: string, to: string, products: list<array<string, mixed>>, others: list<array<string, mixed>>, gross: float, upsell_value: float, upsell_orders: int}
     */
    public function products(array $snapshot, string $from, string $to): array
    {
        // A snapshot from before products were kept per day has them per month.
        $lists = isset($snapshot['product_days'])
            ? collect($snapshot['product_days'])->filter(fn (array $day, string $date) => $date >= $from && $date <= $to)
            : collect($snapshot['months'])->filter(fn (array $month, string $key) => $key >= substr($from, 0, 7) && $key <= substr($to, 0, 7));
        $products = [];
        $others = [];
        $upsold = [];
        foreach ($lists as $list) {
            foreach ($list['products'] ?? [] as $name => $figures) {
                self::addUp($products[$name], $figures);
            }
            foreach ($list['others'] ?? [] as $name => $figures) {
                self::addUp($others[$name], $figures);
            }
            foreach ($list['upsold'] ?? [] as $host => $items) {
                foreach ($items as $name => $figures) {
                    self::addUp($upsold[$host][$name], $figures);
                }
            }
        }

        $days = collect($snapshot['days'])->filter(fn (array $day, string $date) => $date >= $from && $date <= $to);
        $gross = (float) $days->sum('gross');
        $row = fn (array $figures, string $name) => [
            'value' => $figures['sales'], 'upsell_value' => 0.0, 'upsell_sales' => 0.0, 'upsell_orders' => 0, 'upsell_qty' => 0, ...$figures,
            'name' => $name, 'share' => $gross ? $figures['sales'] / $gross : 0.0,
        ];

        return [
            'from' => $from,
            'to' => $to,
            'products' => collect($products)
                ->map(function (array $figures, string $name) use ($row, $upsold) {
                    $product = $row($figures, $name);
                    $product['upsold'] = collect($upsold[$name] ?? [])
                        ->map(fn (array $item, string $itemName) => [...$item, 'name' => $itemName])
                        ->sortByDesc('value')->values()->all();
                    $product['upsold_value'] = (float) array_sum(array_column($product['upsold'], 'value'));

                    return $product;
                })
                ->sort(fn (array $a, array $b) => [$a['name'] === self::OTHERS, $b['sales']] <=> [$b['name'] === self::OTHERS, $a['sales']])
                ->values()->all(),
            'others' => collect($others)->map($row)->sortByDesc('value')->values()->all(),
            'gross' => $gross,
            'upsell_value' => (float) $days->sum('upsell_value'),
            'upsell_orders' => (int) $days->sum('upsell_orders'),
        ];
    }

    /**
     * @param  array<string, int|float>|null  $row
     * @param  array<string, int|float>  $figures
     */
    private static function addUp(?array &$row, array $figures): void
    {
        foreach ($figures as $key => $value) {
            $row[$key] = ($row[$key] ?? 0) + $value;
        }
    }

    /**
     * @param  Collection<string, array<string, int|float>>|Collection<int, array<string, mixed>>  $rows
     * @return array<string, int|float|null>
     */
    private function summed(Collection $rows): array
    {
        $sums = [];
        foreach (self::SUMMED as $key) {
            $sums[$key] = $rows->sum($key);
        }

        return [
            ...$sums,
            // Churned isn't limited by page, so customers still waiting for their page check count here too.
            'net' => $sums['added'] + $sums['added_waiting'] - $sums['all_lost'],
            'churn_rate' => self::rate($sums['all_lost'], $sums['all_due']),
            'fsd_churn_rate' => self::rate($sums['fsd_lost'], $sums['fsd_due']),
            'crd_churn_rate' => self::rate($sums['crd_lost'], $sums['crd_due']),
            // Retained and Repeat are out of the leads due that month: their bases are those leads.
            'retained_base' => $sums['fsd_leads'],
            'repeat_base' => $sums['crd_leads'],
            'retained_rate' => self::rate($sums['retained'], $sums['fsd_leads']),
            // Every FSD retained / CRD repeat customer: within 30 days of running out, late (after them) and early (before
            // running out); late and early count on the month they ordered.
            'retained_total' => $sums['retained'] + $sums['fsd_late'] + $sums['fsd_early'],
            'repeat_total' => $sums['repeat'] + $sums['crd_late'] + $sums['crd_early'],
            'repeat_rate' => self::rate($sums['repeat'], $sums['crd_leads']),
            // Overall conversion uses the cards' totals: due leads plus late and early customers, on both sides; due_ is leads due only.
            'due_conversion_customers' => $sums['retained'] + $sums['repeat'],
            'due_conversion_base' => $sums['fsd_leads'] + $sums['crd_leads'],
            'due_conversion_rate' => self::rate($sums['retained'] + $sums['repeat'], $sums['fsd_leads'] + $sums['crd_leads']),
            'late_customers' => $lateCustomers = $sums['fsd_late'] + $sums['crd_late'],
            'early_total' => $earlyCustomers = $sums['fsd_early'] + $sums['crd_early'],
            'conversion_customers' => $sums['converted'],
            'conversion_base' => $sums['fsd_leads'] + $sums['crd_leads'] + $sums['converted_not_due'],
            'conversion_rate' => self::rate($sums['converted'], $sums['fsd_leads'] + $sums['crd_leads'] + $sums['converted_not_due']),
            'aov' => $sums['orders'] ? $sums['gross'] / $sums['orders'] : null,
            'early_days_average' => $sums['orders_early'] ? $sums['early_days'] / $sums['orders_early'] : null,
            'orders_in_range' => $sums['orders_fsd'] + $sums['orders_crd'] + $sums['orders_within'],
            // Late orders not from a due lead (e.g. a page or product not counted as a lead).
            'orders_late_other' => $sums['orders_late'] - $sums['orders_late_fsd'] - $sums['orders_late_crd'],
            'sc_aov' => $sums['sc_orders'] ? $sums['sc_gross'] / $sums['sc_orders'] : null,
            'bc_aov' => $sums['bc_orders'] ? $sums['bc_gross'] / $sums['bc_orders'] : null,
        ];
    }

    /**
     * The rates of the whole range: each team's churned ÷ due added over its complete months (every month when none is complete).
     *
     * @param  Collection<int, array<string, mixed>>  $months
     * @return array{churn_rate: ?float, fsd_churn_rate: ?float, crd_churn_rate: ?float, churn_due: int, churn_lost: int, churn_label: string}
     */
    private function overallChurn(Collection $months): array
    {
        $complete = $months->reject(fn (array $month) => $month['churn_partial']);
        $counted = $complete->isEmpty() ? $months : $complete;

        return [
            'churn_rate' => self::rate($counted->sum('all_lost'), $counted->sum('all_due')),
            'fsd_churn_rate' => self::rate($counted->sum('fsd_lost'), $counted->sum('fsd_due')),
            'crd_churn_rate' => self::rate($counted->sum('crd_lost'), $counted->sum('crd_due')),
            'churn_due' => $counted->sum('all_due'),
            'churn_lost' => $counted->sum('all_lost'),
            'churn_label' => $counted->count() === 1 ? $counted->first()['label'] : $counted->first()['label'].'–'.$counted->last()['label'],
            'churn_lists' => collect(['all' => 'Overall', 'fsd' => 'FSD leads', 'crd' => 'CRD leads'])->map(fn (string $name, string $list) => [
                'name' => $name,
                'due' => $counted->sum("{$list}_due"),
                'lost' => $counted->sum("{$list}_lost"),
                'reactivation' => $counted->sum("{$list}_reactivation"),
                'back' => $counted->sum("{$list}_due") - $counted->sum("{$list}_lost") - $counted->sum("{$list}_reactivation"),
                'rate' => self::rate($counted->sum("{$list}_lost"), $counted->sum("{$list}_due")),
            ])->all(),
        ];
    }

    /**
     * What the figures of a range say, one short line each, worked out from the figures themselves.
     *
     * @param  list<array<string, mixed>>  $months
     * @param  array<string, mixed>  $totals
     * @param  list<array<string, mixed>>  $products
     * @return list<string>
     */
    public function insights(array $months, array $totals, array $products): array
    {
        $count = fn (int|float $value) => number_format($value);
        $top = collect($products)->firstWhere(fn (array $product) => $product['name'] !== self::OTHERS);
        $waiting = $totals['fsd_waiting'] + $totals['crd_waiting'];
        $shecom = self::rate($totals['shecom_gross'], $totals['gross']);
        $lines = [];

        if (collect($months)->filter(fn (array $month) => $month['repeat_rate'] !== null)->count() > 1) {
            $lines[] = 'Recent repeat rates read lower: newer customers had less time to rebuy.';
        }
        if ($totals['fsd_open'] + $totals['crd_open'] > 0) {
            $lines[] = $count($totals['fsd_open'] + $totals['crd_open']).' leads are still within their '.self::ORDER_WINDOW_DAYS.' days to order: recent rates can still go up.';
        }
        if ($top) {
            $lines[] = $top['name'].' is '.number_format($top['share'] * 100).'% of sales.';
        }
        if ($waiting) {
            $lines[] = $count($waiting).' leads still waiting for their page check. Don\'t quote lead totals yet.';
        }
        if ($shecom !== null && $shecom < .99) {
            $lines[] = number_format($shecom * 100).'% of sales at Shecom\'s amount, the rest at Pancake\'s.';
        }

        return $lines;
    }

    /**
     * The range's CRD wins for In short, one card each: the best sales month, CRD repeat, FSD retained and the best
     * month for CRD leads' conversion. A month still running on $today counts at its full-month pace for sales. A
     * change is only named when it went up.
     *
     * @param  list<array<string, mixed>>  $months
     * @param  array<string, mixed>  $totals
     * @return list<array{kind: string, title: string, value: string, line: string, change: ?string}>
     */
    public function wins(array $months, array $totals, CarbonImmutable $today): array
    {
        if ($months === []) {
            return [];
        }

        $running = $today->isLastOfMonth() ? null : $today->format('Y-m');
        $pace = $today->daysInMonth / $today->day;
        $paced = fn (array $month) => $month['key'] === $running ? $month['gross'] * $pace : $month['gross'];
        $percent = fn (?float $rate) => number_format(($rate ?? 0) * 100, 1).'%';
        $first = $months[0];
        $last = $months[count($months) - 1];
        // A rate's rise from the first month that has it to the last, in points; null when it didn't rise.
        $rise = function (string $key) use ($months, $last) {
            $base = collect($months)->first(fn (array $month) => $month[$key] !== null && $month['key'] !== $last['key']);
            $points = $base && $last[$key] !== null ? ($last[$key] - $base[$key]) * 100 : null;

            return $points !== null && $points > .05 ? '▲ +'.number_format($points, 1).' pts since '.$base['label'] : null;
        };
        $wins = [];

        $best = collect($months)->sortByDesc($paced)->first();
        if ($best['gross'] > 0) {
            $growth = count($months) > 1 && $first['gross'] > 0 ? ($paced($last) - $first['gross']) / $first['gross'] * 100 : null;
            $wins[] = [
                'kind' => 'sales',
                'title' => 'Best sales month',
                'value' => self::shortPeso($paced($best)),
                'line' => $best['label'].($best['key'] === $running ? ' at its full-month pace' : '').' was the best month for sales'.($growth !== null && $growth > .05 ? ', and sales are up '.number_format($growth).'% since '.$first['label'].'.' : '.'),
                'change' => $growth !== null && $growth > .05 ? '▲ +'.number_format($growth, 1).'% since '.$first['label'] : null,
            ];
        }
        // CRD repeat and FSD retained: every such customer (within 30 days, late and early), with the parts.
        $parts = fn (int $onTime, float $rate, int $due, int $late, int $early) => number_format($onTime).' within '.self::ORDER_WINDOW_DAYS.' days of running out ('
            .$percent($rate).' of '.number_format($due).' due) + '.number_format($late).' late + '.number_format($early).' early.';
        if (($totals['repeat_total'] ?? $totals['repeat']) > 0) {
            $total = $totals['repeat_total'] ?? $totals['repeat'];
            $wins[] = [
                'kind' => 'crd',
                'title' => 'CRD repeat',
                'value' => number_format($total).' '.($total === 1 ? 'customer' : 'customers'),
                'line' => 'ordered through a CRA again: '.$parts($totals['repeat'], (float) $totals['repeat_rate'], $totals['repeat_base'], $totals['crd_late'] ?? 0, $totals['crd_early'] ?? 0),
                'change' => $rise('repeat_rate'),
            ];
        }
        if (($totals['retained_total'] ?? $totals['retained']) > 0) {
            $total = $totals['retained_total'] ?? $totals['retained'];
            $wins[] = [
                'kind' => 'fsd',
                'title' => 'FSD retained',
                'value' => number_format($total).' '.($total === 1 ? 'customer' : 'customers'),
                'line' => 'placed their first order through a CRA: '.$parts($totals['retained'], (float) $totals['retained_rate'], $totals['retained_base'], $totals['fsd_late'] ?? 0, $totals['fsd_early'] ?? 0),
                'change' => $rise('retained_rate'),
            ];
        }
        $converted = collect($months)->filter(fn (array $month) => $month['conversion_rate'] !== null);
        if ($converted->isNotEmpty()) {
            $top = $converted->sortByDesc('conversion_rate')->first();
            $isLatest = $converted->count() > 1 && $top['key'] === $converted->last()['key'];
            $wins[] = [
                'kind' => 'conversion',
                'title' => 'Conversion',
                'value' => $percent($top['conversion_rate']),
                'line' => 'of leads due in '.$top['label'].' plus customers who ordered late or early that month ordered through a CRA'.($isLatest ? ', the highest so far.' : '.'),
                'change' => $isLatest ? '▲ Best month so far' : null,
            ];
        }

        return $wins;
    }

    /** ₱4.30M from a million, ₱460K from ten thousand, else the exact pesos. */
    private static function shortPeso(float $value): string
    {
        return match (true) {
            abs($value) >= 1000000 => '₱'.number_format($value / 1000000, 2).'M',
            abs($value) >= 10000 => '₱'.number_format($value / 1000).'K',
            default => '₱'.number_format($value),
        };
    }

    private static function rate(int|float $part, int|float $of): ?float
    {
        return $of ? $part / $of : null;
    }

    /**
     * @param  Collection<string, Collection<string, array<string, int|float>>>  $byMonth
     * @return list<array<string, mixed>>
     */
    private function periods(Collection $byMonth, string $period): array
    {
        $rows = [];

        foreach ($byMonth as $key => $days) {
            $month = CarbonImmutable::parse($key.'-01');

            if ($period === 'monthly') {
                $rows[] = ['label' => $month->format('M Y'), ...$this->summed($days)];
            } elseif ($period === 'daily') {
                foreach ($days as $date => $day) {
                    $rows[] = ['label' => CarbonImmutable::parse($date)->format('M j'), ...$this->summed(collect([$day]))];
                }
            } else {
                foreach (MonthWeeks::for($month) as $week) {
                    $inWeek = $days->filter(fn (array $day, string $date) => $date >= $week['start']->toDateString() && $date <= $week['end']->toDateString());
                    if ($inWeek->isNotEmpty()) {
                        $rows[] = ['label' => $week['label'], ...$this->summed($inWeek)];
                    }
                }
            }
        }

        return $rows;
    }

    /**
     * Leads, acquired leads, which leads ordered (retained / repeat) and where each CRA order came from, from every
     * delivery on record and every CRA order of the year.
     *
     * @param  array<string, array<string, int|float>>  $days
     */
    private function addLeads(array &$days, CarbonImmutable $yearStart, CarbonImmutable $today): void
    {
        $batches = $this->sortDeliveriesIntoBatches($yearStart, $today);
        $last = $today->toDateString();
        $windowEnd = [];
        $until = function (string $ranOut) use (&$windowEnd) {
            return $windowEnd[$ranOut] ??= gmdate('Y-m-d', strtotime($ranOut.' 00:00:00 UTC') + self::ORDER_WINDOW_DAYS * 86400);
        };

        foreach ($batches as $batch) {
            rewind($batch);
            $firstDelivery = [];
            $leads = [];
            $orders = [];
            $supplies = [];

            while (($line = fgets($batch)) !== false) {
                if (str_starts_with($line, self::ORDER_LINE)) {
                    [, $customer, $day, $orderId, $boughtBefore] = explode("\t", rtrim($line, "\n"));
                    $orders[$customer][] = [$day, $orderId, $boughtBefore === '1'];

                    continue;
                }
                [$customer, $team, $page, $delivered, $ranOut, $orderId, $supplyUntil] = explode("\t", rtrim($line, "\n"));
                $supplies[$customer][] = [$delivered, $supplyUntil, $team];

                if (! isset($firstDelivery[$customer]) || $delivered < $firstDelivery[$customer][0]) {
                    $firstDelivery[$customer] = [$delivered, $team, $page, $orderId];
                }
                if ($ranOut !== '') {
                    $slot = $team.'_'.$page;
                    $month = substr($ranOut, 0, 7);
                    if (! isset($leads[$month][$customer][$slot]) || $ranOut < $leads[$month][$customer][$slot][0]) {
                        $leads[$month][$customer][$slot] = [$ranOut, $orderId];
                    }
                }
            }
            fclose($batch);

            // The leads an order can belong to: listed FSD and CRD leads, including those that ran out in the 30 days
            // before the year (not counted themselves). customer => list of [out-of-stock day, team, order id].
            $listedLeads = [];
            // Customers due that month (a listed lead counted on the board): Conversion's base has them once.
            $dueIn = [];
            foreach ($leads as $month => $customers) {
                foreach ($customers as $customer => $slots) {
                    // One customer, one lead per month: confirmed pages first, then CRD over FSD.
                    foreach (['crd_listed' => 'crd_leads', 'fsd_listed' => 'fsd_leads', 'crd_waiting' => 'crd_waiting', 'fsd_waiting' => 'fsd_waiting'] as $slot => $metric) {
                        if (isset($slots[$slot])) {
                            [$ranOut, $orderId] = $slots[$slot];
                            if (isset($days[$ranOut])) {
                                $days[$ranOut][$metric]++;
                                $this->lists[$metric][$month][] = "{$customer}|{$orderId}|{$ranOut}";
                            }
                            if ($slot === 'crd_listed' || $slot === 'fsd_listed') {
                                $listedLeads[$customer][] = [$ranOut, substr($slot, 0, 3), $orderId];
                                if (isset($days[$ranOut])) {
                                    $dueIn[$customer][$month] = true;
                                }
                            }
                            break;
                        }
                    }
                }
            }
            unset($leads);

            // Each CRA order goes to one place: the latest lead whose 30 days it falls in, which then counts as ordered.
            $ordered = [];
            // How each customer bought on each order month, per team: customer => month => team => kind => [day, order id].
            // Within 30 days of running out, late (after them) or early (supply still running); counted once a month below.
            $bought = [];
            // Early reorderers not due that month (early_customers), once per customer per month.
            $earlyCounted = [];
            foreach ($orders as $customer => $customerOrders) {
                foreach ($customerOrders as [$day, $orderId, $boughtBefore]) {
                    $match = null;
                    foreach ($listedLeads[$customer] ?? [] as $index => $lead) {
                        if ($lead[0] <= $day && $day <= $until($lead[0]) && ($match === null || $lead[0] > $listedLeads[$customer][$match][0])) {
                            $match = $index;
                        }
                    }

                    if ($match !== null) {
                        $ordered[$customer][$match] = true;
                        $source = 'orders_'.$listedLeads[$customer][$match][1];
                        $bought[$customer][substr($day, 0, 7)][$listedLeads[$customer][$match][1]]['within'] ??= [$day, $listedLeads[$customer][$match][2]];
                    } else {
                        // The last supply that ran out before the order day, and the latest-ending one still running.
                        $runsOutOn = null;
                        $runningTeam = null;
                        $ranOutOn = null;
                        foreach ($supplies[$customer] ?? [] as [$delivered, $supplyUntil, $supplyTeam]) {
                            if ($delivered < $day && $day < $supplyUntil) {
                                if ($runsOutOn === null || $supplyUntil > $runsOutOn) {
                                    $runningTeam = $supplyTeam;
                                }
                                $runsOutOn = max($runsOutOn ?? $supplyUntil, $supplyUntil);
                            } elseif ($supplyUntil < $day) {
                                $ranOutOn = max($ranOutOn ?? $supplyUntil, $supplyUntil);
                            }
                        }

                        if ($ranOutOn !== null && $day <= $until($ranOutOn)) {
                            $source = 'orders_within';
                        } elseif ($runsOutOn !== null) {
                            $source = 'orders_early';
                            $days[$day]['early_days'] += (int) round((strtotime($runsOutOn) - strtotime($day)) / 86400);
                            $month = substr($day, 0, 7);
                            $isDueThisMonth = collect($listedLeads[$customer] ?? [])->contains(fn (array $lead) => str_starts_with($lead[0], $month));
                            if (! $isDueThisMonth && ! isset($earlyCounted[$customer][$month])) {
                                $earlyCounted[$customer][$month] = true;
                                $days[$day]['early_customers']++;
                            }
                            // Early customers go by the team of the supply they were still using.
                            $bought[$customer][$month][$runningTeam]['early'] ??= [$day, $orderId];
                        } elseif ($ranOutOn !== null) {
                            $source = 'orders_late';
                            // Late, but still the FSD or CRD lead it was: the latest time they were due before the order.
                            $lateLead = null;
                            foreach ($listedLeads[$customer] ?? [] as $index => $lead) {
                                if ($lead[0] < $day && ($lateLead === null || $lead[0] > $listedLeads[$customer][$lateLead][0])) {
                                    $lateLead = $index;
                                }
                            }
                            if ($lateLead !== null) {
                                $lateTeam = $listedLeads[$customer][$lateLead][1];
                                $days[$day]['orders_late_'.$lateTeam]++;
                                $bought[$customer][substr($day, 0, 7)][$lateTeam]['late'] ??= [$day, $orderId];
                            }
                        } else {
                            $source = $boughtBefore || (isset($firstDelivery[$customer]) && $firstDelivery[$customer][0] < $day) ? 'orders_reorder' : 'orders_new';
                        }
                    }
                    $days[$day][$source]++;
                }
            }

            foreach ($listedLeads as $customer => $customerLeads) {
                foreach ($customerLeads as $index => [$ranOut, $team, $orderId]) {
                    if (! isset($days[$ranOut])) {
                        continue;
                    }
                    if (! isset($ordered[$customer][$index]) && $until($ranOut) > $last) {
                        $days[$ranOut][$team.'_open']++;
                    }
                }
            }

            // FSD retained / CRD repeat count on the month the customer ordered, each customer once a month per team: within
            // 30 days of running out first, then late, then early. Conversion has each customer once a month across both
            // teams, and its base adds those who weren't due that month.
            foreach ($bought as $customer => $byMonth) {
                foreach ($byMonth as $month => $byTeam) {
                    $firstDay = null;
                    foreach ($byTeam as $team => $kinds) {
                        $kind = isset($kinds['within']) ? 'within' : (isset($kinds['late']) ? 'late' : 'early');
                        [$day, $orderId] = $kinds[$kind];
                        if (! isset($days[$day])) {
                            continue;
                        }
                        $metric = $kind === 'within' ? ($team === 'fsd' ? 'retained' : 'repeat') : $team.'_'.$kind;
                        $days[$day][$metric]++;
                        if ($kind === 'within') {
                            $this->lists[$metric][$month][] = "{$customer}|{$orderId}|{$day}";
                        }
                        $firstDay = $firstDay === null ? $day : min($firstDay, $day);
                    }
                    if ($firstDay !== null) {
                        $days[$firstDay]['converted']++;
                        if (! isset($dueIn[$customer][$month])) {
                            $days[$firstDay]['converted_not_due']++;
                        }
                    }
                }
            }
            unset($bought, $dueIn);

            foreach ($firstDelivery as $customer => [$delivered, $team, $page, $orderId]) {
                if ($team === LogisticsOrder::TEAM_FSD && isset($days[$delivered]) && $page !== 'other') {
                    $metric = $page === 'listed' ? 'added' : 'added_waiting';
                    $days[$delivered][$metric]++;
                    $this->lists[$metric][substr($delivered, 0, 7)][] = "{$customer}|{$orderId}|{$delivered}";
                }
            }
        }
    }

    /**
     * Read every delivery on record, a chunk at a time, and write what the leads need to temporary files, each customer always
     * in the same file. A year has too many customers to hold at once; a file's worth is small. Each line is customer, team,
     * page (listed, waiting or other), delivered day, out-of-stock day (empty when it isn't a lead) and order id. The
     * year's CRA orders follow as ORDER_LINE lines (writeCraOrders()).
     *
     * @return list<resource>
     */
    private function sortDeliveriesIntoBatches(CarbonImmutable $yearStart, CarbonImmutable $today): array
    {
        $last = $today->toDateString();
        // Leads that ran out shortly before the year still claim the year's first orders.
        $yearFrom = $yearStart->subDays(self::ORDER_WINDOW_DAYS)->toDateString();
        $handled = $this->firstHandledByCra();
        $accounts = PancakeOrder::crdAccounts();
        $pages = PancakePage::whereNotNull('page_id')->get(['page_id', 'counts_from'])
            ->mapWithKeys(fn (PancakePage $page) => [(string) $page->page_id => $page->counts_from?->toDateString()])->all();
        $completeMonths = $this->backfill->completeMonths();
        $products = [];
        $product = function (string $name, string $on) use (&$products) {
            return $products[$name.'|'.$on] ??= $this->catalog->match($name, $on) ?? false;
        };
        $batches = [];
        for ($i = 0; $i < self::LEAD_BATCHES; $i++) {
            $batches[] = tmpfile();
        }

        $consider = function (object $row, string $team, string $name) use ($batches, $product, $pages, $completeMonths, $handled, $yearFrom, $last) {
            $delivered = substr((string) $row->delivered_date, 0, 10);
            $listed = $product($name, $delivered);

            if (! $listed || ! $listed->consumption_days) {
                return;
            }

            $customer = (string) ($row->customer_key ?: 'order:'.$row->order_id);
            $orderedOn = substr((string) ($row->ordered_on ?? $delivered), 0, 10);
            $page = $row->page_id === null || $row->page_id === ''
                ? (isset($completeMonths[substr($orderedOn, 0, 7)]) || $orderedOn > PancakePageBackfill::LAST_MONTH.'-31' ? 'other' : 'waiting')
                : (array_key_exists((string) $row->page_id, $pages) && ($pages[(string) $row->page_id] === null || $pages[(string) $row->page_id] <= $orderedOn) ? 'listed' : 'other');
            $qty = $row->qty ?? $this->qtyFromItems($row->items ?? null, $listed, $product, $orderedOn);
            // The est. out-of-stock date of every delivery, a lead or not: orders before it were placed with supply left.
            $supplyUntil = gmdate('Y-m-d', strtotime($delivered.' 00:00:00 UTC') + (max(1, (int) $qty) * $listed->consumption_days - 1) * 86400);
            $ranOut = '';

            if ($page !== 'other') {
                $ranOut = $supplyUntil;

                if ($ranOut < $yearFrom || $ranOut > $last || ($team === LogisticsOrder::TEAM_FSD && isset($handled[$customer]) && $handled[$customer] < $ranOut)) {
                    $ranOut = '';
                }
            }

            fwrite($batches[crc32($customer) % self::LEAD_BATCHES], "{$customer}\t{$team}\t{$page}\t{$delivered}\t{$ranOut}\t{$row->order_id}\t{$supplyUntil}\n");
        };

        DB::table('logistics_orders')
            ->leftJoin('pancake_orders', 'pancake_orders.pancake_order_id', '=', 'logistics_orders.order_id')
            ->leftJoin('delivered_orders', 'delivered_orders.order_id', '=', 'logistics_orders.order_id')
            ->select([
                'logistics_orders.id', 'logistics_orders.order_id', 'logistics_orders.team', 'logistics_orders.product', 'logistics_orders.qty', 'logistics_orders.delivered_date',
                'logistics_orders.phone_key as customer_key', 'pancake_orders.items', 'pancake_orders.page_id', 'pancake_orders.seller_name', 'pancake_orders.ordered_on',
                'delivered_orders.qty as saved_qty',
            ])
            ->chunkById(2000, function (Collection $rows) use ($consider, $accounts) {
                foreach ($rows as $row) {
                    // FSD deliveries keep their quantity in delivered_orders; order items can read low.
                    $row->qty ??= $row->saved_qty;
                    $consider($row, self::teamOf($row->seller_name, $row->team, $accounts, $row->ordered_on), (string) $row->product);
                }
            }, 'logistics_orders.id', 'id');

        // Older deliveries, except any order already read above. Each chunk looks up only its own orders: joined in one
        // query, Postgres expected the "not in logistics" join to leave one row and matched every older delivery to its
        // Pancake order for each chunk (about 100 seconds a chunk on live, so the refresh never finished).
        DB::table('delivered_orders')
            ->where('delivered_date', '<', LogisticsOrder::coveredFrom())
            ->select(['id', 'order_id', 'product_raw', 'qty', 'delivered_date', 'phone_number'])
            ->chunkById(2000, function (Collection $rows) use ($consider, $accounts) {
                $orderIds = $rows->pluck('order_id')->map(fn ($orderId) => (string) $orderId)->all();
                $readAbove = DB::table('logistics_orders')->whereIn('order_id', $orderIds)->pluck('order_id')
                    ->mapWithKeys(fn ($orderId) => [(string) $orderId => true])->all();
                $pancake = DB::table('pancake_orders')->whereIn('pancake_order_id', $orderIds)
                    ->get(['pancake_order_id', 'phone_key', 'page_id', 'seller_name', 'ordered_on'])
                    ->keyBy(fn (object $order) => (string) $order->pancake_order_id);

                foreach ($rows as $row) {
                    if (isset($readAbove[(string) $row->order_id])) {
                        continue;
                    }
                    $order = $pancake[(string) $row->order_id] ?? null;
                    $row->page_id = $order?->page_id;
                    $row->seller_name = $order?->seller_name;
                    $row->ordered_on = $order?->ordered_on;
                    $row->customer_key = $order?->phone_key ?: LeadGenerator::normalizePhone((string) $row->phone_number);
                    $consider($row, self::teamOf($row->seller_name, LogisticsOrder::TEAM_FSD, $accounts, $row->ordered_on), (string) $row->product_raw);
                }
            });

        $this->writeCraOrders($batches, $yearStart, $today);

        return $batches;
    }

    /**
     * The year's CRA orders, the same ones the Orders figure counts (every one but deleted, tagged or not), into each
     * customer's batch: ORDER_LINE, customer, day, order id and 1 when they had a confirmed Pancake order on an earlier day.
     *
     * @param  list<resource>  $batches
     */
    private function writeCraOrders(array $batches, CarbonImmutable $from, CarbonImmutable $to): void
    {
        // A month at a time: the database driver holds a whole result in memory.
        for ($start = $from; $start->lessThanOrEqualTo($to); $start = $start->addMonth()) {
            $end = $start->endOfMonth()->startOfDay()->min($to);
            $accounts = self::monthsAccounts($start, $end);
            if ($accounts->isEmpty()) {
                continue;
            }
            $orders = ConversionBreakdown::craOrders($accounts, $start, $end)
                ->select(['pancake_orders.pancake_order_id', 'pancake_orders.phone_key', 'pancake_orders.ordered_on', 'pancake_orders.status'])
                ->get();
            $firstOrdered = [];
            foreach ($orders->pluck('phone_key')->filter()->unique()->chunk(1000) as $phones) {
                PancakeOrder::counted()->whereIn('phone_key', $phones->values()->all())
                    ->where('ordered_on', '<', $end->addDay()->toDateString())
                    ->selectRaw('phone_key, min(ordered_on) as first_on')->groupBy('phone_key')->toBase()->get()
                    ->each(function (object $row) use (&$firstOrdered) {
                        $firstOrdered[$row->phone_key] = substr((string) $row->first_on, 0, 10);
                    });
            }

            foreach ($orders as $order) {
                $customer = (string) ($order->phone_key ?: 'order:'.$order->pancake_order_id);
                $day = $order->ordered_on->toDateString();
                $boughtBefore = isset($firstOrdered[$customer]) && $firstOrdered[$customer] < $day ? '1' : '0';
                fwrite($batches[crc32($customer) % self::LEAD_BATCHES], self::ORDER_LINE."\t{$customer}\t{$day}\t{$order->pancake_order_id}\t{$boughtBefore}\n");
            }
        }
    }

    /**
     * CRD = sold by an account on the CRD team list, once it was CRD's (PancakeAccounts::crdFrom()); an order Pancake
     * doesn't have keeps its delivery's team.
     *
     * @param  list<string>  $accounts
     */
    private static function teamOf(?string $seller, string $deliveryTeam, array $accounts, ?string $orderedOn): string
    {
        if ($seller === null) {
            return $deliveryTeam;
        }

        return PancakeOrder::isCrdAccount($seller, $accounts) && PancakeAccounts::crdOn($seller, substr((string) $orderedOn, 0, 10))
            ? LogisticsOrder::TEAM_CRD : LogisticsOrder::TEAM_FSD;
    }

    /**
     * A delivery without a quantity: the order's items of that product.
     */
    private function qtyFromItems(?string $items, object $listed, callable $product, string $on): int
    {
        $qty = 0;
        foreach (json_decode((string) $items, true) ?: [] as $item) {
            $match = $product((string) ($item['name'] ?? ''), $on);
            if ($match && $match->is($listed)) {
                $qty += (int) ($item['qty'] ?? 0);
            }
        }

        return $qty ?: 1;
    }

    /**
     * Each customer's first day handled by a CRA: their earliest order from a CRD account or lead assigned to a CRA.
     *
     * @return array<string, string>
     */
    private function firstHandledByCra(): array
    {
        $first = [];

        PancakeAccounts::whereSoldAsCrd(DB::table('pancake_orders')->whereIn('seller_name', PancakeOrder::crdAccounts())->whereNotNull('phone_key'))
            ->selectRaw('phone_key, min(ordered_on) as first_on')->groupBy('phone_key')->get()
            ->each(function (object $row) use (&$first) {
                $first[$row->phone_key] = substr((string) $row->first_on, 0, 10);
            });

        foreach (DB::table('leads')->whereNotNull('assigned_to')->whereNotNull('assigned_at')->select('phone_number', 'assigned_at')->cursor() as $lead) {
            $customer = LeadGenerator::normalizePhone((string) $lead->phone_number);
            $day = substr((string) $lead->assigned_at, 0, 10);
            if ($customer !== '' && (! isset($first[$customer]) || $day < $first[$customer])) {
                $first[$customer] = $day;
            }
        }

        return $first;
    }

    /**
     * @param  array<string, array<string, int|float>>  $days
     */
    private function addChurn(array &$days, CarbonImmutable $from, CarbonImmutable $to): void
    {
        foreach ($this->churn->perDeadline($from, $to) as $list => $deadlines) {
            foreach ($deadlines as $day => $counts) {
                if (isset($days[$day])) {
                    $days[$day]["{$list}_due"] += $counts['customers'];
                    $days[$day]["{$list}_lost"] += $counts['lost'];
                    $days[$day]["{$list}_reactivation"] += $counts['reactivation'];
                }
            }
        }
    }

    /**
     * Every CRA's gross sales and confirmed orders, and the same orders per product per day ($productDays: Y-m-d =>
     * products, others and upsold), so Top products can show any dates.
     *
     * @param  array<string, array<string, int|float>>  $days
     * @param  array<string, array<string, mixed>>  $productDays
     */
    private function addSales(array &$days, array &$productDays, CarbonImmutable $from, CarbonImmutable $to): void
    {
        // A month at a time: the database driver holds a whole result in memory.
        for ($start = $from; $start->lessThanOrEqualTo($to); $start = $start->addMonth()) {
            $end = $start->endOfMonth()->startOfDay()->min($to);
            $accounts = self::monthsAccounts($start, $end);
            if ($accounts->isEmpty()) {
                continue;
            }
            $phones = ConversionBreakdown::craOrders($accounts, $start, $end)
                ->select('pancake_orders.phone_key')->distinct()->whereNotNull('pancake_orders.phone_key')->pluck('phone_key');
            $firstBought = $this->firstBought($phones, $end);

            foreach (ConversionBreakdown::craOrders($accounts, $start, $end)->cursor() as $order) {
                $day = $order->ordered_on->toDateString();
                // Every CRA order but a deleted one counts, canceled too, as in Shecom's Retention sales.
                $counted = true;
                $days[$day]['gross'] += $order->sales();
                $days[$day]['shecom_gross'] += (float) ($order->shecom_sales ?? 0);
                $days[$day]['orders'] += $counted ? 1 : 0;
                // Segmentation vs Broadcast: the same gross and orders, by tag.
                $type = array_search($order->counted_type, self::SALES_TYPES, true) ?: 'sc';
                $days[$day]["{$type}_gross"] += $order->sales();
                $days[$day]["{$type}_orders"] += $counted ? 1 : 0;

                // Upsell: a product the customer hasn't bought before, on an order with one they have (the host: the
                // biggest of those, so an upsell is filed once). Without one bought before, every item is main.
                $items = $this->productSales->split($order);
                // Earlier items under the names they'd have on this order's day, so both sides name products alike.
                $bought = [];
                foreach ($firstBought[$order->phone_key] ?? [] as $raw => $first) {
                    if ($first < $day) {
                        $bought[$this->productSales->nameOn((string) $raw, $day)] = true;
                    }
                }
                $boughtBefore = fn (array $item) => isset($bought[$item['name']]);
                $host = $items->filter($boughtBefore)->sortByDesc('value')->first();
                $upsold = false;

                $seen = [];
                foreach ($items as $item) {
                    $upsell = $host !== null && ! $boughtBefore($item);
                    $upsold = $upsold || $upsell;
                    $name = $item['listed'] ? $item['name'] : self::OTHERS;
                    self::addItem($productDays[$day]['products'][$name], $name, $item, $counted, $upsell, $seen);

                    // What Others holds, by the item's own name in the order.
                    if (! $item['listed']) {
                        self::addItem($productDays[$day]['others'][$item['name']], 'others:'.$item['name'], $item, $counted, $upsell, $seen);
                    }

                    if ($upsell) {
                        self::addItem($productDays[$day]['upsold'][$host['name']][$item['name']], 'upsold:'.$item['name'], $item, $counted, false, $seen);
                        $days[$day]['upsell_value'] += $item['value'];
                    }
                }
                $days[$day]['upsell_orders'] += $counted && $upsold ? 1 : 0;
            }
        }
    }

    /**
     * The Pancake accounts of the CRAs who worked in $from–$to: today's CRAs and those disabled after $from, so a CRA
     * who left still counts for the months they sold (as Shecom does).
     *
     * @return Collection<string, int>
     */
    private static function monthsAccounts(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return ConversionBreakdown::accounts(LeadGenerator::crasBetween($from, $to));
    }

    /**
     * Add an item to a product's figures: its share of gross (sales), what it sold for (value), qty and orders (an order
     * once per row, by $seenKey), and its value, qty and orders again under upsell_ when it was an upsell, with its
     * share of gross as upsell_sales. Qty and orders
     * count confirmed orders only, as the sales card does.
     *
     * @param  array<string, int|float>|null  $row
     * @param  array{name: string, listed: bool, qty: int, sales: float, value: float}  $item
     * @param  array<string, true>  $seen
     */
    private static function addItem(?array &$row, string $seenKey, array $item, bool $counted, bool $upsell, array &$seen): void
    {
        $row ??= ['sales' => 0.0, 'value' => 0.0, 'orders' => 0, 'qty' => 0];
        $row['sales'] += $item['sales'];
        if ($upsell) {
            $row['upsell_sales'] = ($row['upsell_sales'] ?? 0.0) + $item['sales'];
        }

        foreach ($upsell ? ['', 'upsell_'] : [''] as $prefix) {
            $row[$prefix.'value'] = ($row[$prefix.'value'] ?? 0.0) + $item['value'];
            $row[$prefix.'qty'] = ($row[$prefix.'qty'] ?? 0) + ($counted ? $item['qty'] : 0);
            $row[$prefix.'orders'] = ($row[$prefix.'orders'] ?? 0) + ($counted && ! isset($seen[$prefix.$seenKey]) ? 1 : 0);
            if ($counted) {
                $seen[$prefix.$seenKey] = true;
            }
        }
    }

    /**
     * The first day each customer bought each item, by its name in Pancake, from every Pancake order up to $to (any
     * seller, not canceled or deleted).
     *
     * @param  Collection<int, string>  $phones
     * @return array<string, array<string, string>> phone key => item name => Y-m-d
     */
    private function firstBought(Collection $phones, CarbonImmutable $to): array
    {
        $first = [];

        foreach ($phones->chunk(1000) as $chunk) {
            $orders = PancakeOrder::counted()->whereIn('phone_key', $chunk->all())
                ->where('ordered_on', '<', $to->addDay()->toDateString())
                ->get(['phone_key', 'ordered_on', 'items']);

            foreach ($orders as $order) {
                $day = $order->ordered_on->toDateString();
                foreach ($this->productSales->rawNames($order) as $raw) {
                    if (! isset($first[$order->phone_key][$raw]) || $day < $first[$order->phone_key][$raw]) {
                        $first[$order->phone_key][$raw] = $day;
                    }
                }
            }
        }

        return $first;
    }
}
