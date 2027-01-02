<?php

namespace App\Support;

use App\Services\PancakeClient;
use App\Services\PancakeOrderCreator;
use Illuminate\Validation\Rule;

/**
 * The Create order form (orders._create-form) as a draft's data: its rules, and the clean-up before it is saved. A
 * product added from the list brings only its variation (name, product and price come from Pancake), an item with
 * quantity 0 is taken off, free shipping means no shipping fee, and an edited address loses the last order's location
 * ids so Pancake reads the new one. Used by SMS Reminders → Ready to order and Pancake Chats → Ready to Order.
 */
class OrderDraftForm
{
    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'bill_full_name' => ['required', 'string', 'max:120'],
            'bill_phone_number' => ['required', 'string', 'max:20'],
            'address' => ['required', 'string', 'max:300'],
            'original_address' => ['nullable', 'string', 'max:300'],
            'province_id' => ['nullable', 'string', 'max:40'],
            'district_id' => ['nullable', 'string', 'max:40'],
            'commune_id' => ['nullable', 'string', 'max:40'],
            'location' => ['nullable', 'string', 'max:200'],
            'items' => ['array'],
            'items.*.variation_id' => ['nullable', 'string', 'max:64'],
            'items.*.product_id' => ['nullable', 'string', 'max:64'],
            'items.*.name' => ['nullable', 'string', 'max:200'],
            'items.*.quantity' => ['nullable', 'integer', 'min:0', 'max:999'],
            'items.*.price' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'page_id' => ['nullable', 'string', 'max:40'],
            'warehouse_id' => ['nullable', 'string', 'max:64'],
            'shipping_fee' => ['required', 'integer', 'min:0', 'max:100000'],
            'free_shipping' => ['nullable', 'boolean'],
            'discount' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'note' => ['nullable', 'string', 'max:500'],
            'note_print' => ['nullable', 'string', 'max:300'],
            'crd_tag' => ['nullable', Rule::in(array_keys(PancakeOrderCreator::CRD_TAGS))],
            'last_order' => ['nullable', 'string', 'max:40'],
        ];
    }

    /**
     * The validated form as a draft's data.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function form(array $data): array
    {
        // A product added from the list brings only its variation: its name, product and price come from Pancake.
        $catalog = null;
        $data['items'] = collect($data['items'] ?? [])->map(function (array $item) use (&$catalog) {
            if (filled($item['variation_id'] ?? null) && blank($item['name'] ?? null)) {
                $catalog ??= collect(rescue(fn () => app(PancakeClient::class)->productVariations(), [], false))->keyBy('variation_id');
                $known = $catalog[$item['variation_id']] ?? null;
                $item = [...$item, 'name' => $known['label'] ?? $known['name'] ?? 'Product', 'product_id' => $known['product_id'] ?? null, 'price' => $item['price'] ?? $known['price'] ?? 0];
            }

            return $item;
        })->all();

        // Free shipping: no shipping fee on the order.
        $data['free_shipping'] = (bool) ($data['free_shipping'] ?? false);
        if ($data['free_shipping']) {
            $data['shipping_fee'] = 0;
        }
        $data['discount'] = (int) ($data['discount'] ?? 0);

        $addressKept = trim($data['address']) === trim((string) ($data['original_address'] ?? ''));

        return [
            ...collect($data)->except(['items', 'original_address'])->all(),
            // An edited address loses the last order's location ids: Pancake reads the new one.
            'province_id' => $addressKept ? ($data['province_id'] ?? null) : null,
            'district_id' => $addressKept ? ($data['district_id'] ?? null) : null,
            'commune_id' => $addressKept ? ($data['commune_id'] ?? null) : null,
            'location' => $addressKept ? ($data['location'] ?? null) : null,
            'items' => collect($data['items'] ?? [])
                ->filter(fn (array $item) => filled($item['variation_id'] ?? null) && (int) ($item['quantity'] ?? 0) > 0)
                ->map(fn (array $item) => ['product_id' => $item['product_id'] ?? null, 'variation_id' => $item['variation_id'], 'name' => (string) ($item['name'] ?? 'Product'),
                    'quantity' => (int) $item['quantity'], 'price' => (int) ($item['price'] ?? 0)])
                ->values()->all(),
        ];
    }
}
