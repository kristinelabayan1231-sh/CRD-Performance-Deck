<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An order a CRA prepares for a customer in Ready to order (Create order), filled in from their last Pancake order.
 * It stays a draft until she presses Create: then it is made in Pancake POS (PancakeOrderCreator) and keeps the order's
 * id; is_ai marks one the AI follow-up agent filled in from the customer's confirmed text (AI-assisted, on the site
 * only). $data holds the form: customer, address (with Pancake's location ids while unchanged), items, page, warehouse,
 * shipping fee (or free shipping), discount, order note, the note printed on the waybill and the CRD tag picked
 * (crd_tag: segmentation or broadcast, required to Create).
 *
 * @property array{bill_full_name: string, bill_phone_number: string, address: string, province_id: ?string, district_id: ?string, commune_id: ?string, location: string, items: list<array{product_id: ?string, variation_id: string, name: string, quantity: int, price: int}>, page_id: ?string, warehouse_id: ?string, shipping_fee: int, free_shipping?: bool, discount?: int, note: ?string, note_print?: ?string, crd_tag?: ?string, last_order: ?string} $data
 */
#[Fillable(['phone_key', 'user_id', 'data', 'pancake_order_id', 'created_in_pancake_at', 'created_by', 'error', 'is_ai'])]
class OrderDraft extends Model
{
    protected function casts(): array
    {
        return [
            'data' => 'array',
            'created_in_pancake_at' => 'datetime',
            'is_ai' => 'boolean',
        ];
    }

    /**
     * Drafts not sent to Pancake yet.
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('created_in_pancake_at');
    }

    public function cra(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Items total in whole pesos, before shipping.
     */
    public function itemsTotal(): int
    {
        return (int) collect($this->data['items'] ?? [])->sum(fn (array $item) => (int) $item['quantity'] * (int) $item['price']);
    }

    public function codTotal(): int
    {
        return max(0, $this->itemsTotal() + (int) ($this->data['shipping_fee'] ?? 0) - (int) ($this->data['discount'] ?? 0));
    }
}
