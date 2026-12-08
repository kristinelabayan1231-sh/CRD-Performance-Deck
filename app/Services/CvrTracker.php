<?php

namespace App\Services;

use App\Models\CustomerLink;
use App\Models\CvrDayEntry;
use App\Models\CvrOrderEntry;
use App\Models\Lead;
use App\Models\LogisticsOrder;
use App\Models\PancakeOrder;
use App\Models\User;
use App\Support\PancakeAccounts;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * CVR Tracker: one CRA's reorders for one day, laid out like the CRAs' Google Sheet.
 *
 * Orders = the CRA's own Pancake orders that day tagged CRD - BROADCAST or CRD - SEGMENTATION, not canceled or deleted,
 * by when they were created. Untagged ones are left out (they're in the order issues). Gross sales (and Broadcast /
 * Segmentation sales, AOV) also count the canceled ones, as the dashboard does; they aren't listed. Deleted ones are left
 * out entirely.
 * Assigned = Type of Order is Segmentation, or the order's number matches a lead assigned to any CRA in the Segmentation
 * Tracker (leads added from POS sales left out, since they come from the order itself); otherwise Pancake.
 * Total # of Orders = the customer's delivered orders before that day (Customer Database, merged numbers too) + this one.
 * Engaged / Reserved / Not answering = the CRA's Segmentation Tracker leads on that day's list (the paired lead day when
 * a working date is set): a Time of Contact and feedback other than PURCHASED / Repeat Purchase = Reserve /
 * status PJR/Inactive/CBR/Drop call. An exclusive CRA's are their Exclusive Lead Tracker leads, the same rows on that day's list.
 * # of engagements and CVR = the CRA's Daily I.S. card that day: its Total number of engagements and Overall conversion rate.
 * An exclusive CRA's orders are also labelled Exclusive (the customer is one of her assigned exclusive leads or has an order
 * with the exclusive POS tag, ExclusiveLeads::exclusiveCustomers()) or Normal (a customer she caters on Pancake, not assigned), with each one's sales and the overall.
 */
class CvrTracker
{
    /**
     * @return array{orders: list<array<string, mixed>>, summary: array<string, int|float|null>, sheet_missing: list<array{customer: string, amount: ?float}>, issues: Collection<int, array<string, mixed>>}
     */
    public function day(User $cra, CarbonImmutable $day): array
    {
        $orders = $this->orders($cra, $day);
        $entries = CvrOrderEntry::whereIn('pancake_order_id', $orders->pluck('pancake_order_id'))->get()->keyBy('pancake_order_id');
        // The sheet's order first, then the rest by time.
        $orders = $orders->sortBy(fn (PancakeOrder $order) => [$entries->get($order->pancake_order_id)?->position ?? PHP_INT_MAX, $order->ordered_at?->getTimestamp() ?? 0, $order->id]);
        $assigned = self::assignedNumbers($orders->pluck('phone_key')->filter()->unique()->values()->all());
        $earlier = $this->deliveredBefore($orders->pluck('phone_key')->filter()->unique()->values()->all(), $day);
        $exclusiveCustomers = $cra->isExclusiveOn(WorkingDate::leadDayFor($day))
            ? app(ExclusiveLeads::class)->exclusiveCustomers($cra, $day)
            : null;
        $isExclusive = fn (?string $phoneKey) => $exclusiveCustomers === null ? null : isset($exclusiveCustomers[(string) $phoneKey]);

        // Canceled: not listed, but in gross sales as on the dashboard (by their Type of Order, corrected or tagged). Deleted: left out.
        $notCounted = $this->ordersQuery($cra, $day, counted: false)->where('status', PancakeOrder::CANCELED)
            ->get(['pancake_order_id', 'phone_key', 'conversion_type', 'total_price', 'total_discount', 'items_total', 'shecom_sales']);
        $types = CvrOrderEntry::whereIn('pancake_order_id', $notCounted->pluck('pancake_order_id'))->whereNotNull('order_type')->pluck('order_type', 'pancake_order_id');
        $canceled = $notCounted->map(fn (PancakeOrder $order) => [
            'type' => $types[$order->pancake_order_id] ?? $order->conversion_type,
            'amount' => $order->sales(),
            'exclusive' => $isExclusive($order->phone_key),
        ]);

        $rows = $orders->map(function (PancakeOrder $order) use ($entries, $assigned, $earlier, $isExclusive) {
            $entry = $entries[$order->pancake_order_id] ?? null;
            $type = $entry?->order_type ?? $order->conversion_type;
            $matched = self::matchesAssignedLead($order, $entry, $assigned);

            return [
                'id' => $order->pancake_order_id,
                'total_orders' => $order->phone_key ? ($earlier[$order->phone_key] ?? 0) + 1 : null,
                'phone' => $order->phone_number,
                'page' => $order->page_name,
                'customer' => $order->customer_name,
                'amount' => $order->sales(),
                // Pancake's discount on the order (the Amount is before it, as Shecom counts it).
                'discount' => (float) ($order->total_discount ?? 0),
                'assigned' => self::isAssignedLead($order, $entry, $assigned),
                'matched' => $matched,
                // Exclusive CRA only: from her exclusive leads (true) or her Pancake leads (false); null for other CRAs.
                'exclusive' => $isExclusive($order->phone_key),
                'seller' => $order->seller_name,
                'upsell' => $entry?->upsell,
                'tagged_type' => $order->conversion_type,
                'type' => $type,
                'point_of_contact' => $entry?->point_of_contact,
                'time' => $order->ordered_at?->copy()->setTimezone(config('segmentation.timezone')),
            ];
        })->values()->all();

        return [
            'orders' => $rows,
            'summary' => $this->summary($cra, $day, collect($rows), $canceled),
            'sheet_missing' => CvrDayEntry::where('user_id', $cra->id)->whereDate('date', $day)->value('sheet_missing') ?? [],
            'issues' => app(CraIssues::class)->for(collect([$cra]), $day)
                ->filter(fn (array $issue) => $issue['day']?->isSameDay($day))->values(),
        ];
    }

    /**
     * Each CRA's number of orders on $day, for the CRA tabs.
     *
     * @param  Collection<int, User>  $cras
     * @return Collection<int, int> cra id => orders
     */
    public function orderCounts(Collection $cras, CarbonImmutable $day): Collection
    {
        return $cras->mapWithKeys(fn (User $cra) => [$cra->id => $this->ordersQuery($cra, $day)->count()]);
    }

    /**
     * The Pancake order ids on the CRA's CVR Tracker from $from to $to (the # of Orders of each day added up).
     *
     * @return Collection<int, string>
     */
    public function orderIdsBetween(User $cra, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return $this->ordersQuery($cra, $from, to: $to)->pluck('pancake_order_id')->map(fn ($id) => (string) $id);
    }

    /**
     * PC Report: each CRA's CVR Tracker orders on $day per page of $pages (PageOrders::pageMatcher()): how many and their
     * amount, and whether some of them have no page yet (saved before pages were).
     *
     * @param  Collection<int, User>  $cras
     * @param  list<string>  $pages
     * @return array{totals: array<int, array<string, array{orders: int, amount: float}>>, missingPage: bool}
     */
    public function pageTotals(Collection $cras, array $pages, CarbonImmutable $day): array
    {
        $pageOf = PageOrders::pageMatcher($pages);
        $totals = [];
        $missingPage = false;

        foreach ($cras as $cra) {
            $totals[$cra->id] = [];
            foreach ($this->ordersQuery($cra, $day)->get(['page_id', 'page_name', 'total_price', 'total_discount', 'items_total', 'shecom_sales']) as $order) {
                $missingPage = $missingPage || ($order->page_id === null && $order->page_name === null);
                $page = $pageOf($order);
                if ($page !== null) {
                    $totals[$cra->id][$page]['orders'] = ($totals[$cra->id][$page]['orders'] ?? 0) + 1;
                    $totals[$cra->id][$page]['amount'] = ($totals[$cra->id][$page]['amount'] ?? 0) + $order->sales();
                }
            }
        }

        return ['totals' => $totals, 'missingPage' => $missingPage];
    }

    /**
     * @return Collection<int, PancakeOrder>
     */
    private function orders(User $cra, CarbonImmutable $day): Collection
    {
        return $this->ordersQuery($cra, $day)
            ->get(['id', 'pancake_order_id', 'ordered_at', 'seller_name', 'customer_name', 'phone_number', 'phone_key', 'page_name', 'conversion_type', 'total_price', 'total_discount', 'items_total', 'shecom_sales']);
    }

    /**
     * The CRA's tagged orders on $day: their own, under their Pancake account or its aliases (unless counted for another
     * CRA), and others' counted for them. With $to, every day from $day to $to.
     */
    private function ordersQuery(User $cra, CarbonImmutable $day, bool $counted = true, ?CarbonImmutable $to = null): Builder
    {
        $sellers = PancakeAccounts::keysOf($cra);
        $claimed = CvrOrderEntry::whereNotNull('user_id')->select('pancake_order_id');

        return $this->tagged($day, $counted, $to)->where(fn (Builder $q) => $q
            ->when($sellers, fn (Builder $q) => $q->whereIn('seller_name', $sellers)->whereNotIn('pancake_order_id', (clone $claimed)->where('user_id', '!=', $cra->id)))
            ->orWhereIn('pancake_order_id', (clone $claimed)->where('user_id', $cra->id)));
    }

    private function tagged(CarbonImmutable $day, bool $counted = true, ?CarbonImmutable $to = null): Builder
    {
        return PancakeOrder::crdSales()->when($counted, fn (Builder $q) => $q->counted())
            ->whereIn('conversion_type', [PancakeOrder::BROADCAST, PancakeOrder::SEGMENTATION])
            ->when($to, fn (Builder $q) => $q->where('ordered_on', '>=', $day->toDateString())->where('ordered_on', '<', $to->addDay()->toDateString()),
                fn (Builder $q) => $q->whereDate('ordered_on', $day));
    }

    /**
     * Whether the order is an Assigned lead (else Pancake): its Type of Order is Segmentation, or it matches an assigned lead.
     *
     * @param  array<string, true>  $assignedNumbers  from assignedNumbers()
     */
    public static function isAssignedLead(PancakeOrder $order, ?CvrOrderEntry $entry, array $assignedNumbers): bool
    {
        return ($entry?->order_type ?? $order->conversion_type) === PancakeOrder::SEGMENTATION
            || self::matchesAssignedLead($order, $entry, $assignedNumbers);
    }

    /**
     * The sheet's Assigned / Pancake pick when there is one, else whether the number matches a lead assigned to any CRA.
     *
     * @param  array<string, true>  $assignedNumbers  from assignedNumbers()
     */
    private static function matchesAssignedLead(PancakeOrder $order, ?CvrOrderEntry $entry, array $assignedNumbers): bool
    {
        return $entry?->lead_source !== null
            ? $entry->lead_source === CvrOrderEntry::ASSIGNED
            : $order->phone_key !== null && isset($assignedNumbers[$order->phone_key]);
    }

    /**
     * The numbers among $phoneKeys that belong to a lead assigned to a CRA in the Segmentation Tracker.
     *
     * @param  list<string>  $phoneKeys
     * @return array<string, true>
     */
    public static function assignedNumbers(array $phoneKeys): array
    {
        if ($phoneKeys === []) {
            return [];
        }

        // Lead numbers are stored as entered: 9…, 09…, 639… or +639….
        $formats = collect($phoneKeys)->flatMap(fn (string $key) => [$key, '0'.$key, '63'.$key, '+63'.$key])->all();

        return Lead::whereNotNull('assigned_to')->withoutPosSales()->whereIn('phone_number', $formats)->pluck('phone_number')
            ->mapWithKeys(fn (string $phone) => [LeadGenerator::normalizePhone($phone) => true])->all();
    }

    /**
     * Each number's customer's delivered orders before $day, every number of a merged customer counted together.
     *
     * @param  list<string>  $phoneKeys
     * @return array<string, int>
     */
    public function deliveredBefore(array $phoneKeys, CarbonImmutable $day): array
    {
        if ($phoneKeys === []) {
            return [];
        }

        $primaryOf = collect($phoneKeys)->mapWithKeys(fn (string $key) => [$key => $key])
            ->replace(CustomerLink::whereIn('phone_key', $phoneKeys)->pluck('primary_phone_key', 'phone_key'));
        $members = CustomerLink::whereIn('primary_phone_key', $primaryOf->values()->unique())->pluck('primary_phone_key', 'phone_key');
        // Every number => its customer's main number (replace(), not merge(): numbers are numeric keys).
        $customerOf = $primaryOf->values()->unique()->mapWithKeys(fn ($key) => [$key => (string) $key])->replace($members);

        $delivered = LogisticsOrder::covered()->where('non_crd', false)
            ->whereIn('phone_key', $customerOf->keys()->map(fn ($key) => (string) $key)->all())->where('delivered_date', '<', $day->toDateString())
            ->pluck('phone_key')->countBy(fn (string $key) => (string) $customerOf[$key]);

        return $primaryOf->map(fn ($primary) => (int) ($delivered[(string) $primary] ?? 0))->all();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, int|float|null>
     */
    /**
     * @param  Collection<int, array{type: ?string, amount: float, exclusive: ?bool}>  $canceled  canceled orders, in gross sales only
     */
    private function summary(User $cra, CarbonImmutable $day, Collection $rows, Collection $canceled): array
    {
        $ofType = fn (string $type) => $rows->where('type', $type);
        $canceledOf = fn (string $type) => (float) $canceled->where('type', $type)->sum('amount');
        $gross = (float) $rows->sum('amount') + (float) $canceled->sum('amount');
        $leads = Lead::where('assigned_to', $cra->id)->withoutPosSales()->whereDate('listed_on', WorkingDate::leadDayFor($day));

        $status = [
            'engaged' => (clone $leads)->whereNotNull('contact_time')
                ->where(fn ($q) => $q->whereNull('feedback')->orWhere('feedback', '!=', 'purchased'))->count(),
            'reserved' => (clone $leads)->where('repeat_purchase', 'reserve')->count(),
            'not_answering' => (clone $leads)->where('status', 'pjr_drop_call')->count(),
        ];
        $unconfirmed = CvrDayEntry::where('user_id', $cra->id)->whereDate('date', $day)->value('unconfirmed');
        // # of engagements and CVR: the CRA's Daily I.S. card (Total number of engagements, Overall conversion rate).
        $statement = app(DailyIncomeStatement::class)->day(collect([$cra]), $day)['cras'][$cra->id]['total'];

        return [
            'gross' => $gross,
            'bc_orders' => $ofType(PancakeOrder::BROADCAST)->count(),
            'bc_amount' => (float) $ofType(PancakeOrder::BROADCAST)->sum('amount') + $canceledOf(PancakeOrder::BROADCAST),
            'sc_orders' => $ofType(PancakeOrder::SEGMENTATION)->count(),
            'sc_amount' => (float) $ofType(PancakeOrder::SEGMENTATION)->sum('amount') + $canceledOf(PancakeOrder::SEGMENTATION),
            'canceled' => ['orders' => $canceled->count(), 'amount' => (float) $canceled->sum('amount'),
                'bc_amount' => $canceledOf(PancakeOrder::BROADCAST), 'sc_amount' => $canceledOf(PancakeOrder::SEGMENTATION)],
            'orders' => $rows->count(),
            'aov' => $rows->isEmpty() ? null : $gross / $rows->count(),
            'engagements' => (int) $statement['engagements'],
            'cvr' => $statement['conversion'],
            'contacted' => $rows->whereNotNull('point_of_contact')->count(),
            'unconfirmed' => $unconfirmed,
            ...$status,
            'status_total' => (int) $unconfirmed + array_sum($status),
            'pancake_leads' => $rows->where('assigned', false)->count(),
            'assigned_leads' => $rows->where('assigned', true)->count(),
            // Exclusive CRA only: her exclusive leads' and her Pancake (normal) leads' orders and gross, canceled in gross.
            'split' => $cra->isExclusiveOn(WorkingDate::leadDayFor($day))
                ? collect(['exclusive' => true, 'normal' => false])->map(fn (bool $isExclusive) => [
                    'orders' => $rows->where('exclusive', $isExclusive)->count(),
                    'gross' => (float) $rows->where('exclusive', $isExclusive)->sum('amount') + (float) $canceled->where('exclusive', $isExclusive)->sum('amount'),
                ])->all()
                : null,
        ];
    }
}
