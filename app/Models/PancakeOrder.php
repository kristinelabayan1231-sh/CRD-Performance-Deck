<?php

namespace App\Models;

use App\Support\PancakeAccounts;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A Pancake POS order, kept for Segmentation Productivity and Conversion Breakdown.
 */
#[Fillable([
    'pancake_order_id', 'ordered_on', 'ordered_at', 'seller_pancake_id', 'seller_name', 'customer_name',
    'phone_number', 'phone_key', 'status', 'status_name', 'total_price', 'total_discount', 'items_total', 'items', 'non_crd', 'tsd_upsell', 'page_name', 'page_id', 'conversation_id', 'tags', 'conversion_type',
])]
class PancakeOrder extends Model
{
    /** Pancake POS statuses that don't count as an order: 6 canceled, 7 deleted. */
    public const NOT_COUNTED_STATUSES = [6, 7];

    /** Pancake POS statuses for the dashboard's Cancelled / Waiting tile: 6 canceled, 11 waiting for goods. */
    public const CANCELED = 6;

    public const WAITING = 11;

    public const CANCELLED_OR_WAITING_STATUSES = [self::CANCELED, self::WAITING];

    /** Delivered to the customer. */
    public const DELIVERED = 3;

    /** Returning (4) or Returned (5). */
    public const RETURN_STATUSES = [4, 5];

    /** conversion_type values: orders tagged "CRD - BROADCAST" or "CRD - SEGMENTATION". */
    public const BROADCAST = 'broadcast';

    public const SEGMENTATION = 'segmentation';

    /** counted_type of an order from before the tags existed (config segmentation.conversion_tags_from). */
    public const UNTAGGED = 'untagged';

    protected function casts(): array
    {
        return [
            'ordered_on' => 'immutable_date',
            'ordered_at' => 'datetime',
            'status' => 'integer',
            'total_price' => 'decimal:2',
            'shecom_sales' => 'decimal:2',
            'shecom_tsd_sales' => 'decimal:2',
            'shecom_product_cost' => 'decimal:2',
            'total_discount' => 'decimal:2',
            'items_total' => 'decimal:2',
            'tags' => 'array',
            'items' => 'array',
            'non_crd' => 'boolean',
            'tsd_upsell' => 'boolean',
        ];
    }

    /**
     * sales() in SQL, for queries that sum it.
     */
    public const SALES_SQL = 'coalesce(shecom_sales, items_total, total_price + coalesce(total_discount, 0))';

    /**
     * The CRA's sale, as Shecom counts it: Shecom's amount (without the child TSD row) once synced, else the items at
     * their price, else Pancake's total plus its discount. Shecom counts the full price before a discount (a GCash
     * payment or prepayment is entered in Pancake as a discount) and without the shipping fee. Pancake's total can't be
     * trusted for that: a GCash order discounted to 0 can still come with the full total.
     * Load items_total and total_discount with total_price and shecom_sales.
     */
    public function sales(): float
    {
        return (float) ($this->shecom_sales ?? $this->items_total ?? $this->total_price + ($this->total_discount ?? 0));
    }

    /**
     * The items at their price (qty × price), or null when an item has no price.
     *
     * @param  list<array{qty?: int, price?: float|int|null}>  $items
     */
    public static function itemsTotalOf(array $items): ?float
    {
        if ($items === [] || in_array(null, array_map(fn (array $item) => $item['price'] ?? null, $items), true)) {
            return null;
        }

        return (float) array_sum(array_map(fn (array $item) => max(1, (int) ($item['qty'] ?? 1)) * (float) $item['price'], $items));
    }

    /**
     * The CRD team's Pancake seller accounts (Settings → Pancake Accounts) as staff keys.
     *
     * @return list<string>
     */
    public static function crdAccounts(): array
    {
        return PancakeAccounts::crdKeys();
    }

    /**
     * Whether a seller (staff key) is one of the CRD team's accounts ($accounts: crdAccounts(), when already read).
     *
     * @param  list<string>|null  $accounts
     */
    public static function isCrdAccount(?string $sellerName, ?array $accounts = null): bool
    {
        return $sellerName !== null && in_array($sellerName, $accounts ?? self::crdAccounts(), true);
    }

    /**
     * Whether this order counts as a confirmed order (not canceled or deleted). Gross sales counts every status but deleted.
     */
    public function isCounted(): bool
    {
        return $this->status === null || ! in_array($this->status, self::NOT_COUNTED_STATUSES, true);
    }

    /**
     * Orders with a product from the Product Consumption list (orders with none are left out everywhere).
     */
    public function scopeCrdProducts(Builder $query): Builder
    {
        return $query->where('non_crd', false);
    }

    /**
     * The orders that count in the CRAs' sales: those with a CRD product, and those with only a TSD upsell product.
     */
    public function scopeCrdSales(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('non_crd', false)->orWhere('tsd_upsell', true));
    }

    public function scopeCounted(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('status')->orWhereNotIn('status', self::NOT_COUNTED_STATUSES));
    }

    /**
     * Which CRD conversion a set of POS tag ids makes the order; segmentation wins when both are there.
     *
     * @param  list<int>  $tagIds
     */
    public static function conversionTypeFor(array $tagIds): ?string
    {
        return match (true) {
            in_array(config('segmentation.conversion_tags.segmentation'), $tagIds, true) => self::SEGMENTATION,
            in_array(config('segmentation.conversion_tags.broadcast'), $tagIds, true) => self::BROADCAST,
            default => null,
        };
    }
}
