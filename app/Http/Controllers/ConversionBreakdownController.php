<?php

namespace App\Http\Controllers;

use App\Models\PancakeOrder;
use App\Models\User;
use App\Services\BuyerTypes;
use App\Services\ConversionBreakdown;
use App\Services\HighValueCustomers;
use App\Services\LeadGenerator;
use App\Services\PancakeSync;
use App\Support\CustomerSearch;
use App\Support\DashboardRange;
use App\Support\MonthWeeks;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ConversionBreakdownController extends Controller
{
    /**
     * Columns the CRA table can be sorted by: key => [label, format].
     */
    public const SORTS = [
        'engagements' => ['Engagements', 'count'],
        'bc_orders' => ['Orders BC', 'count'],
        'bc_rate' => ['BC conv %', 'percent'],
        'leads' => ['Leads', 'count'],
        'sc_orders' => ['Orders SC', 'count'],
        'sc_rate' => ['SC conv %', 'percent'],
        'total_rate' => ['Total conv %', 'percent'],
        'bc_gross' => ['Gross BC', 'money'],
        'sc_gross' => ['Gross SC', 'money'],
        'gross' => ['Gross sales', 'money'],
    ];

    public function index(Request $request, ConversionBreakdown $breakdown, PancakeSync $pancake): View
    {
        $user = $request->user();
        $canViewAll = $user->can('conversion.view_all');
        // Results are on real days (the tracker alone runs on the working date).
        $today = WorkingDate::realToday();

        $filters = $request->validate([
            'view' => ['nullable', Rule::in(['day', 'week', 'month'])],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'month' => ['nullable', 'date_format:Y-m'],
            'week' => ['nullable', 'integer', 'min:1', 'max:5'],
            'sort' => ['nullable', Rule::in(array_keys(self::SORTS))],
            'cras' => ['nullable', 'array'],
            'cras.*' => ['integer'],
        ]);

        $view = $filters['view'] ?? 'day';
        $sort = $filters['sort'] ?? 'total_rate';
        [$period, $compare] = $this->periods($view, $filters, $today);

        // Supervisors who sell as a CRA (User Access) show too, from their "Sells as CRA from" day.
        $allCras = LeadGenerator::salesCrasBetween($period['from'], $period['to']);
        $selected = collect($filters['cras'] ?? [])->map(fn ($id) => (int) $id);
        $shown = match (true) {
            ! $canViewAll => $allCras->where('id', $user->id)->values(),
            $selected->isNotEmpty() => $allCras->whereIn('id', $selected)->values(),
            default => $allCras,
        };

        // Keep today's Pancake numbers fresh when today is on screen; it runs after the page has been sent.
        if ($period['from']->lessThanOrEqualTo($today) && $period['to']->greaterThanOrEqualTo($today)
            && PancakeSync::isStale($today) && ! PancakeSync::isRunning($today)) {
            $pancake->syncLater($today);
        }

        // Days after today have no data yet; keep every range at least one day long.
        $clip = fn (array $range) => [$range['from'], $range['to']->min($today)->max($range['from'])];
        $now = $breakdown->days($shown, ...$clip($period));
        $before = $breakdown->days($shown, ...$clip($compare));

        $rows = $shown->map(fn (User $cra) => [
            'cra' => $cra,
            'now' => ConversionBreakdown::sum($now[$cra->id] ?? []),
            'before' => ConversionBreakdown::sum($before[$cra->id] ?? []),
        ])->sortByDesc(fn (array $row) => $row['now'][$sort] ?? -1)->values();

        $syncDay = $period['to']->min($today);

        return view('conversion.index', [
            'view' => $view,
            'sort' => $sort,
            'sorts' => self::SORTS,
            'period' => $period,
            'compare' => $compare,
            'weeks' => MonthWeeks::for($period['month']),
            'rows' => $rows,
            'total' => ConversionBreakdown::sum($rows->pluck('now')),
            'totalBefore' => ConversionBreakdown::sum($rows->pluck('before')),
            'allCras' => $allCras,
            'selected' => $canViewAll ? $shown->pluck('id')->all() : [],
            'canViewAll' => $canViewAll,
            'canSync' => $canViewAll,
            'missingAccounts' => $shown->filter(fn (User $cra) => ! $cra->pancake_name)->values(),
            'filters' => [...$filters, 'view' => $view, 'sort' => $sort],
            'today' => $today,
            'syncDay' => $syncDay,
            'lastSync' => PancakeSync::lastSync($syncDay),
            'syncing' => PancakeSync::isRunning($syncDay),
            'base' => config('segmentation.leads_per_cra'),
        ]);
    }

    /**
     * The confirmed orders behind the dashboard's tile: the CRAs' own orders tagged CRD - BROADCAST or
     * CRD - SEGMENTATION (not canceled or deleted) in the dashboard's month or range. A CRA sees their own.
     */
    public function orders(Request $request, HighValueCustomers $highValue): View
    {
        $user = $request->user();
        $today = WorkingDate::realToday();
        $filters = $request->validate([
            'month' => ['nullable', 'date_format:Y-m', 'before_or_equal:'.$today->format('Y-m')],
            'from' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today->toDateString()],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'cra' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'show' => ['nullable', Rule::in(array_keys(HighValueCustomers::SHOW))],
        ]);
        $range = DashboardRange::fromFilters($filters, $today);

        $allCras = LeadGenerator::crasBetween($range->from, $range->to);
        $shown = match (true) {
            ! $user->can('conversion.view_all') => $allCras->where('id', $user->id),
            filled($filters['cra'] ?? null) => $allCras->where('id', (int) $filters['cra']),
            default => $allCras,
        };
        $accounts = ConversionBreakdown::accounts($shown);
        $byId = $allCras->keyBy('id');

        // As the dashboard counts them, with the CVR Tracker's corrections (type, and orders counted for another CRA).
        $query = ConversionBreakdown::taggedOrders($accounts, $range->from, $range->to);
        $search = new CustomerSearch($filters['search'] ?? null);
        $query->when(! $search->isEmpty(), fn (Builder $query) => $query->where(fn (Builder $query) => $query
            ->whereLike('pancake_orders.customer_name', $search->like(), caseSensitive: false)
            ->orWhereLike('pancake_orders.pancake_order_id', $search->like(), caseSensitive: false)
            ->when($search->hasNumber(), fn (Builder $query) => $query->orWhere('pancake_orders.phone_key', 'like', '%'.$search->number.'%'))));

        // The list and count are confirmed orders; gross sales counts every status but deleted, as on the dashboard.
        $all = (clone $query)->get();
        $flags = $highValue->flagsForNumbers($all->pluck('phone_key')->filter()->unique()->values()->all());
        $show = $filters['show'] ?? 'all';
        if ($show !== 'all') {
            $all = $all->filter(fn (PancakeOrder $order) => $flags[$order->phone_key][$show] ?? false);
            $query->whereIn('pancake_orders.phone_key', $all->pluck('phone_key')->unique()->map(fn ($key) => (string) $key)->values()->all());
        }
        $gross = $all->sum(fn (PancakeOrder $order) => $order->sales());
        $all = $all->filter(fn (PancakeOrder $order) => $order->isCounted());
        $query->where(fn ($q) => $q->whereNull('pancake_orders.status')->orWhereNotIn('pancake_orders.status', PancakeOrder::NOT_COUNTED_STATUSES));

        $orders = $query->orderByDesc('pancake_orders.ordered_on')->orderByDesc('pancake_orders.ordered_at')->orderByDesc('pancake_orders.id')->paginate(50)->withQueryString();

        return view('conversion.orders', [
            'orders' => $orders,
            'buyerTypes' => rescue(fn () => app(BuyerTypes::class)->forNumbers($orders->getCollection()->pluck('phone_key')->filter()->map(fn ($key) => (string) $key)->all()), []),
            'craFor' => fn (PancakeOrder $order) => $byId[ConversionBreakdown::craFor($order, $accounts) ?? 0] ?? null,
            'highValue' => $flags,
            'count' => $all->count(),
            'gross' => $gross,
            'aov' => $all->count() ? $gross / $all->count() : null,
            'range' => $range,
            'filters' => $filters,
            'allCras' => $allCras,
            'canViewAll' => $user->can('conversion.view_all'),
            'statuses' => config('customers.pos_statuses'),
        ]);
    }

    /**
     * The orders behind one CRA's gross sales for $from–$to (the per-CRA pop-up): their own Pancake orders
     * tagged CRD - BROADCAST or CRD - SEGMENTATION, every status but deleted, with the same amounts, so they add up
     * to the Gross BC, Gross SC and Gross sales shown.
     */
    public function craOrders(Request $request, User $cra): View
    {
        $user = $request->user();
        abort_unless($user->can('conversion.view_all') || $user->is($cra), 403);

        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = CarbonImmutable::parse($data['from']);
        $to = CarbonImmutable::parse($data['to']);
        // A supervisor selling as a CRA counts only from their "Sells as CRA from" day, as in the table.
        $counted = $cra->sells_as_cra_from === null ? $from : $from->max($cra->sells_as_cra_from);

        // As the dashboard counts them, with the CVR Tracker's corrections (type, and orders counted for another CRA).
        $orders = $cra->pancake_name && $counted->lte($to)
            ? ConversionBreakdown::taggedOrders(ConversionBreakdown::accounts(collect([$cra])), $counted, $to)
                // First to most recent, by when the order was created in Pancake.
                ->orderBy('pancake_orders.ordered_at')->orderBy('pancake_orders.id')
                ->get()
            : collect();
        $gross = fn (string $type) => $orders->where('counted_type', $type)->sum(fn (PancakeOrder $order) => $order->sales());

        return view('conversion._cra-orders', [
            'cra' => $cra,
            'orders' => $orders,
            'period' => $from->equalTo($to) ? $from->format('D, M j, Y') : $from->format('M j').' – '.$to->format('M j, Y'),
            'bcGross' => $gross(PancakeOrder::BROADCAST),
            'scGross' => $gross(PancakeOrder::SEGMENTATION),
            'untaggedGross' => $gross(PancakeOrder::UNTAGGED),
            'statuses' => config('customers.pos_statuses'),
        ]);
    }

    /**
     * Pull one day's Pancake engagements and tagged orders now.
     */
    public function sync(Request $request, PancakeSync $pancake): RedirectResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']]);
        $day = CarbonImmutable::parse($data['date']);

        if (PancakeSync::isRunning($day)) {
            return back()->with('status', "Pancake is already syncing {$day->format('M j, Y')}. Refresh in a few minutes.");
        }

        $pancake->syncLater($day, force: true);

        return back()->with('status', "Syncing Pancake for {$day->format('M j, Y')}. It takes a few minutes; refresh to see the new numbers.");
    }

    /**
     * The chosen day, week (1–7, 8–14… from the 1st) or month, and the one before it to compare with.
     *
     * @return array{0: array{from: CarbonImmutable, to: CarbonImmutable, label: string, month: CarbonImmutable}, 1: array{from: CarbonImmutable, to: CarbonImmutable, label: string, month: CarbonImmutable}}
     */
    private function periods(string $view, array $filters, CarbonImmutable $today): array
    {
        if ($view === 'day') {
            $day = CarbonImmutable::parse($filters['date'] ?? $today->toDateString())->min($today);
            $make = fn (CarbonImmutable $d) => ['from' => $d, 'to' => $d, 'label' => $d->format('D, M j'), 'month' => $d->startOfMonth()];

            return [$make($day), $make($day->subDay())];
        }

        $month = CarbonImmutable::parse(($filters['month'] ?? $today->format('Y-m')).'-01')->min($today->startOfMonth());

        if ($view === 'month') {
            $make = fn (CarbonImmutable $m) => ['from' => $m, 'to' => $m->endOfMonth()->startOfDay(), 'label' => $m->format('F Y'), 'month' => $m];

            return [$make($month), $make($month->subMonth())];
        }

        $weeks = MonthWeeks::for($month);
        $number = min((int) ($filters['week'] ?? MonthWeeks::containing($month, $today)), count($weeks));
        $previous = $number > 1 ? $weeks[$number - 2] : collect(MonthWeeks::for($month->subMonth()))->last();
        $make = fn (array $w) => [
            'from' => $w['start'], 'to' => $w['end'], 'number' => $w['number'], 'month' => $w['start']->startOfMonth(),
            'label' => ['1st', '2nd', '3rd', '4th', '5th'][$w['number'] - 1].' week · '.$w['start']->format('M j').'–'.$w['end']->format('j'),
        ];

        return [$make($weeks[$number - 1]), $make($previous)];
    }
}
