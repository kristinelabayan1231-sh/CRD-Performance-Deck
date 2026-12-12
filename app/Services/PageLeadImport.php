<?php

namespace App\Services;

use App\Models\ExclusivePageLead;
use App\Models\Lead;
use App\Models\LogisticsOrder;
use App\Models\PancakeOrder;
use App\Models\User;
use App\Support\PancakeAccounts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Leads from an unpublished page's old orders (config exclusive_leads.page_leads.pages), split evenly across the exclusive
 * CRAs. One lead per customer, from their latest delivered order on the page with a Product Consumption product, for
 * customers with no lead in the tracker and no order since. The leads wait unassigned in the pool; each is set aside for
 * one CRA (ExclusivePageLead), whose list takes a daily share of them (ExclusiveLeads::PAGE).
 *
 * Who caters the page's customers doesn't matter: whoever sold to them on the page (the CRA of the time, a buddy account,
 * any FSD agent), they are split evenly. Customers already a CRA's for another reason keep that CRA instead: their High AOV
 * / VIP CRA, a CRA who claimed them, or the CRA with the most orders when that CRA also handled an order of theirs on
 * another page. Their leads are added to the pool without a share, and the usual rules hand them out.
 */
class PageLeadImport
{
    /** The first month the deck holds Pancake orders for. */
    private const FIRST_ORDER_MONTH = '2025-03';

    public function __construct(private HighValueCustomers $highValue, private CustomerOwners $owners, private PancakeClient $client) {}

    /**
     * Fill in the page ID of the page's orders saved without one, from Pancake's order list for the page, a month at a
     * time from the first month the deck holds. Only empty page IDs are written.
     *
     * @return int orders filled
     */
    public function fillPageIds(string $pageId): int
    {
        if (! isset(config('exclusive_leads.page_leads.pages')[$pageId])) {
            throw new RuntimeException("Page {$pageId} isn't in exclusive_leads.page_leads.pages.");
        }

        $filled = 0;
        $lastMonth = CarbonImmutable::now(config('segmentation.timezone'))->startOfMonth();

        for ($month = CarbonImmutable::parse(self::FIRST_ORDER_MONTH.'-01'); $month->lessThanOrEqualTo($lastMonth); $month = $month->addMonth()) {
            foreach (array_chunk($this->client->orderNumbersOnPage($pageId, $month), 500) as $numbers) {
                // Not through the model: updated_at says when the order last changed in Pancake's sync.
                $filled += PancakeOrder::query()->toBase()->whereIn('pancake_order_id', $numbers)->whereNull('page_id')->update(['page_id' => $pageId]);
            }
        }

        return $filled;
    }

    /**
     * What an import would add, without writing anything.
     *
     * @return array{
     *     page: string,
     *     delivered_customers: int,
     *     skipped: array{in_tracker: int, bought_since: int, no_product: int},
     *     leads: list<array<string, mixed>>,
     *     share: array<string, int>,
     *     kept: array<string, int>,
     *     cras: Collection<int, User>
     * }
     */
    public function plan(string $pageId): array
    {
        $name = config('exclusive_leads.page_leads.pages')[$pageId] ?? null;
        if ($name === null) {
            throw new RuntimeException("Page {$pageId} isn't in exclusive_leads.page_leads.pages.");
        }

        $cras = app(ExclusiveLeads::class)->cras()->sortBy('id')->values();
        if ($cras->isEmpty()) {
            throw new RuntimeException('No active CRA is on the Exclusive Lead Tracker.');
        }

        $latest = $this->latestDeliveredOrders($pageId, $name);
        $skipped = ['in_tracker' => 0, 'bought_since' => 0, 'no_product' => 0];

        $inTracker = $this->numbersWithLeads();
        $latest = array_filter($latest, function (object $order) use ($inTracker, &$skipped) {
            $isIn = isset($inTracker[$order->phone_key]);
            $skipped['in_tracker'] += (int) $isIn;

            return ! $isIn;
        });

        $lastOrdered = $this->lastOrdered(array_keys($latest));
        $latest = array_filter($latest, function (object $order) use ($lastOrdered, &$skipped) {
            $since = ($lastOrdered[$order->phone_key] ?? '') > substr((string) $order->ordered_on, 0, 10);
            $skipped['bought_since'] += (int) $since;

            return ! $since;
        });

        $phones = array_map('strval', array_keys($latest));
        $deliveredOn = $this->deliveredDates(array_map(fn (object $order) => (string) $order->pancake_order_id, $latest));
        $crdCustomers = $this->crdCustomers($phones);
        $keptBy = $this->keptBy($phones, $pageId, $name, $cras);
        $catalog = new ProductCatalog;
        $leads = [];

        foreach ($latest as $phone => $order) {
            $lead = $this->toLead($order, $catalog, $deliveredOn[(string) $order->pancake_order_id] ?? null, isset($crdCustomers[$phone]));

            if ($lead === null) {
                $skipped['no_product']++;

                continue;
            }

            $leads[] = [...$lead, 'kept_by' => $keptBy[(string) $phone] ?? null];
        }

        $leads = $this->split($leads, $cras);
        $nameOf = $cras->mapWithKeys(fn (User $cra) => [$cra->id => $cra->displayName()]);
        $countBy = fn (string $key) => $cras->mapWithKeys(fn (User $cra) => [$nameOf[$cra->id] => collect($leads)->where($key, $cra->id)->count()])->all();

        return [
            'page' => $name,
            'delivered_customers' => count($latest) + $skipped['in_tracker'] + $skipped['bought_since'],
            'skipped' => $skipped,
            'leads' => $leads,
            'share' => $countBy('share_for'),
            'kept' => $countBy('kept_by') + ['Other CRA (not exclusive)' => collect($leads)->whereNotNull('kept_by')->whereNotIn('kept_by', $cras->pluck('id'))->count()],
            'cras' => $cras,
        ];
    }

    /**
     * Save the planned leads: unassigned in the pool, each split one set aside for its CRA. Order numbers already in the
     * tracker are skipped, so running it again adds nothing twice.
     *
     * @param  list<array<string, mixed>>  $leads  from plan()
     * @return array{added: int, shared: int}
     */
    public function apply(string $pageId, array $leads): array
    {
        $now = now();
        $result = ['added' => 0, 'shared' => 0];

        foreach (array_chunk($leads, 500) as $chunk) {
            DB::transaction(function () use ($chunk, $pageId, $now, &$result) {
                $result['added'] += Lead::insertOrIgnore(array_map(
                    fn (array $lead) => [...array_diff_key($lead, ['kept_by' => true, 'share_for' => true]), 'created_at' => $now, 'updated_at' => $now],
                    $chunk,
                ));

                $shareFor = collect($chunk)->whereNotNull('share_for')->pluck('share_for', 'order_id');
                $rows = Lead::whereIn('order_id', $shareFor->keys()->all())->whereNull('assigned_to')->pluck('id', 'order_id')
                    ->map(fn (int $leadId, string $orderId) => [
                        'lead_id' => $leadId, 'user_id' => $shareFor[$orderId], 'page_id' => $pageId, 'created_at' => $now, 'updated_at' => $now,
                    ])->values()->all();
                $result['shared'] += ExclusivePageLead::insertOrIgnore($rows);
            });
        }

        return $result;
    }

    /**
     * Each customer's latest delivered order on the page (by its id, or by its name when saved without one).
     *
     * @return array<string, object> phone key => order
     */
    private function latestDeliveredOrders(string $pageId, string $name): array
    {
        $latest = [];

        $orders = PancakeOrder::query()
            ->where(fn ($q) => $q->where('page_id', $pageId)->orWhere(fn ($q) => $q->whereNull('page_id')->where('page_name', $name)))
            ->where('status', PancakeOrder::DELIVERED)->crdProducts()->whereNotNull('phone_key')
            ->orderBy('ordered_on')->orderBy('id')->toBase()
            ->select(['pancake_order_id', 'phone_key', 'phone_number', 'customer_name', 'ordered_on', 'items']);

        foreach ($orders->cursor() as $order) {
            if (strlen((string) $order->phone_key) === 10) {
                $latest[(string) $order->phone_key] = $order;
            }
        }

        return $latest;
    }

    /**
     * Every number (last 10 digits) with a lead in the tracker.
     *
     * @return array<string, true>
     */
    private function numbersWithLeads(): array
    {
        $numbers = [];
        foreach (Lead::query()->toBase()->select('phone_number')->cursor() as $lead) {
            $numbers[LeadGenerator::normalizePhone((string) $lead->phone_number)] = true;
        }

        return $numbers;
    }

    /**
     * The day of each number's latest counted order, on any page.
     *
     * @param  list<string>  $phones
     * @return array<string, string> phone key => Y-m-d
     */
    private function lastOrdered(array $phones): array
    {
        $last = [];
        foreach (array_chunk(array_map('strval', $phones), 1000) as $chunk) {
            $rows = PancakeOrder::whereIn('phone_key', $chunk)->counted()->toBase()
                ->selectRaw('phone_key, max(ordered_on) as last_on')->groupBy('phone_key')->get();
            foreach ($rows as $row) {
                $last[(string) $row->phone_key] = substr((string) $row->last_on, 0, 10);
            }
        }

        return $last;
    }

    /**
     * The Logistics delivered date of these orders, where Logistics has it.
     *
     * @param  list<string>  $orderIds
     * @return array<string, string> order id => Y-m-d
     */
    private function deliveredDates(array $orderIds): array
    {
        $dates = [];
        foreach (array_chunk(array_values($orderIds), 1000) as $chunk) {
            foreach (LogisticsOrder::whereIn('order_id', $chunk)->toBase()->get(['order_id', 'delivered_date']) as $row) {
                $dates[(string) $row->order_id] = substr((string) $row->delivered_date, 0, 10);
            }
        }

        return $dates;
    }

    /**
     * Numbers a CRD account (any CRA, current or former) has sold a counted order to: their leads are CRD Leads.
     *
     * @param  list<string>  $phones
     * @return array<string, true>
     */
    private function crdCustomers(array $phones): array
    {
        $found = [];
        foreach (array_chunk($phones, 1000) as $chunk) {
            foreach (PancakeOrder::whereIn('phone_key', $chunk)->whereIn('seller_name', PancakeOrder::crdAccounts())->counted()->distinct()->pluck('phone_key') as $phone) {
                $found[(string) $phone] = true;
            }
        }

        return $found;
    }

    /**
     * The customers who stay with a CRA instead of being split: their High AOV / VIP CRA, the CRA who claimed them, or the
     * CRA with the most orders when that CRA also handled one of their orders on another page.
     *
     * @param  list<string>  $phones
     * @param  Collection<int, User>  $cras
     * @return array<string, int> phone key => CRA id
     */
    private function keptBy(array $phones, string $pageId, string $name, Collection $cras): array
    {
        $kept = [];
        $sellers = PancakeAccounts::craBySeller(LeadGenerator::cras())->map(fn (User $cra) => $cra->id);

        foreach (array_chunk($phones, 1000) as $chunk) {
            $highValue = rescue(fn () => $this->highValue->crasFor($chunk), []);
            $claimed = $this->owners->claimed($chunk);
            $byOrders = $this->owners->byOrders($chunk);

            // Which CRAs sold each of them a counted order on another page.
            $offPage = [];
            $rows = PancakeOrder::whereIn('phone_key', $chunk)->counted()->whereIn('seller_name', $sellers->keys()->all())
                ->where(fn ($q) => $q->whereNull('page_id')->orWhere('page_id', '!=', $pageId))
                ->where(fn ($q) => $q->whereNull('page_name')->orWhere('page_name', '!=', $name))
                ->toBase()->get(['phone_key', 'seller_name']);
            foreach ($rows as $row) {
                $offPage[(string) $row->phone_key][$sellers[$row->seller_name]] = true;
            }

            foreach ($chunk as $phone) {
                $owner = $byOrders[$phone] ?? null;
                $keeper = $highValue[$phone] ?? $claimed[$phone]
                    ?? ($owner !== null && isset($offPage[$phone][$owner]) ? $owner : null);

                if ($keeper !== null) {
                    $kept[$phone] = $keeper;
                }
            }
        }

        return $kept;
    }

    /**
     * The lead for a customer's order, as LeadGenerator saves one: out of stock on the delivered date + qty × consumption
     * days − 1, listed on that day. Delivered on Logistics' date, else the order day. Null without a Product Consumption product.
     *
     * @return array<string, mixed>|null
     */
    private function toLead(object $order, ProductCatalog $catalog, ?string $deliveredOn, bool $isCrd): ?array
    {
        $orderedOn = substr((string) $order->ordered_on, 0, 10);
        $items = collect(json_decode((string) $order->items, true) ?: []);
        $product = $items->map(fn (array $item) => $catalog->match((string) ($item['name'] ?? ''), $orderedOn))->filter()->first();
        $days = (int) $product?->consumption_days;

        if ($product === null || $days <= 0) {
            return null;
        }

        $qty = max(1, (int) $items->filter(fn (array $item) => $catalog->match((string) ($item['name'] ?? ''), $orderedOn)?->is($product))
            ->sum(fn (array $item) => (int) ($item['qty'] ?? 0)));
        $delivered = CarbonImmutable::parse($deliveredOn ?? $orderedOn);
        $outOfStock = $delivered->addDays($qty * $days - 1)->toDateString();

        return [
            'order_id' => (string) $order->pancake_order_id,
            'customer_name' => trim((string) $order->customer_name) ?: '—',
            'phone_number' => (string) ($order->phone_number ?: $order->phone_key),
            'product_name' => $product->name,
            'product_raw' => mb_substr($items->pluck('name')->filter()->implode(', '), 0, 255),
            'qty' => $qty,
            'qty_unknown' => false,
            'delivered_date' => $delivered->toDateString(),
            'consumption_days' => $days,
            'est_out_of_stock_date' => $outOfStock,
            'listed_on' => $outOfStock,
            'lead_type' => $isCrd ? Lead::TYPE_CRD : Lead::TYPE_FSD,
        ];
    }

    /**
     * Set each lead not kept by a CRA aside for one of $cras in turn, newest delivery first and CRD before FSD, so every
     * CRA gets the same number (one more at most) and the same mix of old and recent customers.
     *
     * @param  list<array<string, mixed>>  $leads
     * @param  Collection<int, User>  $cras
     * @return list<array<string, mixed>>
     */
    private function split(array $leads, Collection $cras): array
    {
        $ids = $cras->pluck('id')->values()->all();
        $turn = 0;

        $order = collect($leads)->keys()->sortBy([
            fn (int $a, int $b) => strcmp((string) $leads[$a]['lead_type'], (string) $leads[$b]['lead_type']),
            fn (int $a, int $b) => strcmp((string) $leads[$b]['delivered_date'], (string) $leads[$a]['delivered_date']),
            fn (int $a, int $b) => strcmp((string) $leads[$a]['order_id'], (string) $leads[$b]['order_id']),
        ]);

        foreach ($order as $index) {
            $leads[$index]['share_for'] = $leads[$index]['kept_by'] === null ? $ids[$turn++ % count($ids)] : null;
        }

        return array_values($leads);
    }
}
