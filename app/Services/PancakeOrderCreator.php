<?php

namespace App\Services;

use App\Models\OrderDraft;
use App\Models\PancakeOrder;
use App\Models\RestockReminder;
use App\Models\SmsReply;
use App\Models\User;
use App\Support\PancakeBundle;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Ready to order → Create order: an order filled in from the customer's last Pancake order (items with their variation
 * ids, prices, address, page, warehouse and shipping fee; name and number from their texts), kept as a draft while the
 * CRA checks it with the customer, and made in Pancake POS only when she presses Create: status New, the CRA's own
 * Pancake account as seller, her exclusive POS tag plus the CRD tag she picks (CRD - SEGMENTATION or CRD - BROADCAST), linked to the customer's Messenger chat on that page. The order is read back and checked, and the customer is marked
 * reordered (their waiting texts are cancelled).
 */
class PancakeOrderCreator
{
    /** Pancake's order source for Facebook (Messenger) orders. */
    private const FACEBOOK_SOURCE = -1;

    /** The CRD tags a CRA picks from on the form (draft data crd_tag), keys of config segmentation.conversion_tags. */
    public const CRD_TAGS = [PancakeOrder::SEGMENTATION => 'CRD - SEGMENTATION', PancakeOrder::BROADCAST => 'CRD - BROADCAST'];

    public function __construct(private PancakeClient $pancake) {}

    /**
     * The POS tag id of the CRD tag picked on the draft, or null when none is picked.
     */
    public static function crdTagId(OrderDraft $draft): ?int
    {
        $picked = $draft->data['crd_tag'] ?? null;

        return isset(self::CRD_TAGS[$picked]) ? (int) config("segmentation.conversion_tags.{$picked}") : null;
    }

    /**
     * The form for a new order, filled in from the customer's last Pancake order.
     *
     * @return array<string, mixed>
     */
    public function prefill(string $phoneKey, RestockReminder $latest): array
    {
        return $this->prefillFor($phoneKey, $latest->customer_name);
    }

    /**
     * The form for a new order from the customer's last Pancake order, with $name (else the last order's) as the customer.
     *
     * @return array<string, mixed>
     */
    public function prefillFor(string $phoneKey, ?string $name): array
    {
        $order = $this->pancake->latestOrderForPhone($phoneKey);
        $address = $order['shipping_address'] ?? [];
        $location = collect([$address['commnue_name'] ?? null, $address['district_name'] ?? null, $address['province_name'] ?? null])->filter()->join(', ');

        return [
            'bill_full_name' => (string) ($name ?: ($order['bill_full_name'] ?? '')),
            'bill_phone_number' => '0'.$phoneKey,
            'address' => (string) ($address['address'] ?? ''),
            'province_id' => $address['province_id'] ?? null,
            'district_id' => $address['district_id'] ?? null,
            'commune_id' => $address['commune_id'] ?? null,
            'location' => $location,
            'items' => collect($order['items'] ?? [])->filter(fn (array $item) => isset($item['variation_id']))->map(fn (array $item) => [
                'product_id' => $item['product_id'] ?? null,
                'variation_id' => (string) $item['variation_id'],
                // The bundle's code ("2-HERBAL DROPS"): Pancake gives every bundle the product's name.
                'name' => PancakeBundle::label($item['variation_info'] ?? []),
                'product' => trim((string) ($item['variation_info']['name'] ?? '')),
                'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
                'price' => (int) round((float) ($item['variation_info']['retail_price'] ?? 0) - (float) ($item['discount_each_product'] ?? 0)),
            ])->values()->all(),
            'page_id' => $order['page_id'] ?? null,
            'warehouse_id' => $order['warehouse_id'] ?? null,
            'shipping_fee' => (int) round((float) ($order['shipping_fee'] ?? 0)),
            'free_shipping' => false,
            'discount' => 0,
            'note' => null,
            'note_print' => null,
            'last_order' => isset($order['inserted_at']) ? CarbonImmutable::parse($order['inserted_at'])->timezone(config('segmentation.timezone'))->format('M j, Y') : null,
        ];
    }

    /**
     * The CRA's own Pancake seller account id, from the latest order she sold.
     */
    public static function sellerIdFor(User $cra): ?string
    {
        if (! $cra->pancake_name) {
            return null;
        }

        return PancakeOrder::whereRaw('upper(seller_name) = ?', [mb_strtoupper(trim($cra->pancake_name))])
            ->whereNotNull('seller_pancake_id')->latest('ordered_at')->value('seller_pancake_id');
    }

    /**
     * What is sent to Pancake for the draft. With the customer's chat on the order's page, the order is made as a Facebook
     * order of that chat, so it shows in the chat's Recent orders in Pancake like one made there.
     *
     * @param  array{conversation_id: string, post_id: ?string, customer_id: ?string}|null  $chat
     * @return array<string, mixed>
     */
    public function body(OrderDraft $draft, User $cra, ?array $chat = null, bool $exclusiveTag = true): array
    {
        $data = $draft->data;
        $sellerId = self::sellerIdFor($cra);
        // Pancake's location ids only while the address is the last order's; an edited address is parsed by Pancake.
        $ids = array_filter(['province_id' => $data['province_id'] ?? null, 'district_id' => $data['district_id'] ?? null, 'commune_id' => $data['commune_id'] ?? null]);

        return array_filter([
            'bill_full_name' => $data['bill_full_name'],
            'bill_phone_number' => $data['bill_phone_number'],
            'shipping_address' => ['full_name' => $data['bill_full_name'], 'phone_number' => $data['bill_phone_number'], 'address' => $data['address'], 'country_code' => '63', ...$ids],
            'items' => collect($data['items'])->map(fn (array $item) => array_filter([
                'product_id' => $item['product_id'] ?? null,
                'variation_id' => $item['variation_id'],
                'quantity' => (int) $item['quantity'],
                'assigning_seller_id' => $sellerId,
                'variation_info' => ['retail_price' => (int) $item['price']],
            ], fn ($value) => $value !== null))->all(),
            'page_id' => $data['page_id'] ?? null,
            'account' => $chat ? $data['page_id'] : null,
            'order_sources' => $chat ? self::FACEBOOK_SOURCE : null,
            'conversation_id' => $chat['conversation_id'] ?? null,
            'post_id' => $chat['post_id'] ?? null,
            'customer_id' => $chat['customer_id'] ?? null,
            'warehouse_id' => $data['warehouse_id'] ?? null,
            'shipping_fee' => (int) ($data['shipping_fee'] ?? 0),
            'status' => 0,
            'received_at_shop' => false,
            'assigning_seller_id' => $sellerId,
            'tags' => array_values(array_filter([$exclusiveTag && $cra->exclusive_tag_id ? (int) $cra->exclusive_tag_id : null, self::crdTagId($draft)])) ?: null,
            'note' => $data['note'] ?? null,
            'note_print' => $data['note_print'] ?? null,
            'total_discount' => ($data['discount'] ?? 0) > 0 ? (int) $data['discount'] : null,
            'cod' => $draft->codTotal(),
        ], fn ($value) => $value !== null);
    }

    /**
     * Make the draft's order in Pancake POS, check what Pancake saved and mark the customer reordered. $chat links it to
     * that Messenger chat (Pancake Chats knows it); without it, the chat of their newest order on the page is used.
     * Without $exclusiveTag the CRA's exclusive POS tag stays off (an order from a page chat, not her exclusive list).
     *
     * @param  array{conversation_id: string, post_id: ?string, customer_id: ?string}|null  $chat
     * @return array{order_id: string, warnings: list<string>}
     *
     * @throws RuntimeException when it can't be made (nothing is created then) or Pancake refuses it
     */
    public function create(OrderDraft $draft, User $by, ?array $chat = null, bool $exclusiveTag = true): array
    {
        $cra = $draft->cra;
        if ($draft->created_in_pancake_at) {
            throw new RuntimeException("This order was already created in Pancake (#{$draft->pancake_order_id}).");
        }
        if (! self::sellerIdFor($cra)) {
            throw new RuntimeException("{$cra->displayName()} has no Pancake seller account on record (Pancake name \"{$cra->pancake_name}\"). Nothing was created.");
        }
        if (($draft->data['items'] ?? []) === []) {
            throw new RuntimeException('Add at least one item. Nothing was created.');
        }
        if (self::crdTagId($draft) === null) {
            throw new RuntimeException('Pick the CRD tag (Segmentation or Broadcast). Nothing was created.');
        }

        $pageId = $draft->data['page_id'] ?? null;
        $chat ??= $pageId ? $this->pancake->chatLinkFor($draft->phone_key, (string) $pageId) : null;
        $saved = $this->pancake->createOrder($this->body($draft, $cra, $chat, $exclusiveTag));
        $orderId = (string) ($saved['display_id'] ?? $saved['system_id'] ?? $saved['id']);
        $draft->update(['pancake_order_id' => $orderId, 'created_in_pancake_at' => now(), 'created_by' => $by->id, 'error' => null]);

        $warnings = [];
        if (($saved['assigning_seller']['id'] ?? null) !== self::sellerIdFor($cra)) {
            $warnings[] = 'the seller isn\'t '.$cra->pancake_name;
        }
        if ($exclusiveTag && $cra->exclusive_tag_id && ! in_array((int) $cra->exclusive_tag_id, PancakeClient::tagIds($saved), true)) {
            $warnings[] = 'her POS tag is missing';
        }
        if (! in_array(self::crdTagId($draft), PancakeClient::tagIds($saved), true)) {
            $warnings[] = self::CRD_TAGS[$draft->data['crd_tag']].' is missing';
        }
        if ($chat === null) {
            $warnings[] = 'it isn\'t linked to a chat (none of their orders on this page came from one)';
        } elseif (($saved['conversation_id'] ?? null) !== $chat['conversation_id']) {
            $warnings[] = 'Pancake didn\'t link it to the customer\'s chat';
        }
        if ((int) round((float) ($saved['total_price'] ?? 0)) !== $draft->itemsTotal()) {
            $warnings[] = 'Pancake\'s total is ₱'.number_format((float) ($saved['total_price'] ?? 0)).', not ₱'.number_format($draft->itemsTotal());
        }

        self::markReordered($draft->phone_key, $by);

        return ['order_id' => $orderId, 'warnings' => $warnings];
    }

    /**
     * The customer reordered: their latest text is marked, texts and follow-ups still waiting are cancelled, they leave No
     * response and their replies are answered (Conversations → Mark reordered, and a created order).
     */
    public static function markReordered(string $phoneKey, User $by): ?RestockReminder
    {
        $latest = RestockReminder::where('phone_key', $phoneKey)->orderByDesc('remind_on')->orderByDesc('id')->first();
        $latest?->update(['reordered_at' => now()]);
        RestockReminder::where('phone_key', $phoneKey)->whereIn('status', [RestockReminder::PENDING, RestockReminder::QUEUED])->whereNull('handed_at')
            ->update(['status' => RestockReminder::SKIPPED, 'error' => RestockReminder::MARKED_REORDERED, 'status_updated_by' => $by->id]);
        RestockReminder::where('phone_key', $phoneKey)->noResponse()->update(['resolved_at' => now()]);
        SmsReply::where('phone_key', $phoneKey)->whereNull('handled_at')->where('kind', '!=', SmsReply::STOP)
            ->update(['handled_at' => now(), 'handled_by' => $by->id]);

        return $latest;
    }
}
