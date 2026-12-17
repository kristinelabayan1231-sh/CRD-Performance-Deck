<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A customer's Pancake order history, for ranking their restock texts (RestockReminder::scopeOrderByReorderChance) and
 * showing it on the Texts tab: orders (canceled and deleted left out), how many were returned (RTS), what they spent,
 * their last order day, their usual days between orders and the day that rhythm says they are overdue (rhythm_until:
 * twice the usual gap after the last order). Refreshed by reminders:order-stats for customers with texts waiting.
 */
#[Fillable(['phone_key', 'orders', 'returned', 'spent', 'last_ordered_on', 'gap_days', 'rhythm_until', 'updated_at'])]
class CustomerOrderStat extends Model
{
    /** RTS rate counts only from this many orders: one return in two orders says little. */
    public const RTS_FROM_ORDERS = 3;

    /** A customer with RTS_FROM_ORDERS+ orders and at least this share returned is texted last. */
    public const HIGH_RTS = 0.5;

    public const CREATED_AT = null;

    protected $primaryKey = 'phone_key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected function casts(): array
    {
        return [
            'last_ordered_on' => 'date',
            'rhythm_until' => 'date',
        ];
    }

    /**
     * Returned orders as a whole percent of their orders; null with no orders.
     */
    public function rtsPercent(): ?int
    {
        return $this->orders > 0 ? (int) round(100 * $this->returned / $this->orders) : null;
    }

    public function isHighRts(): bool
    {
        return $this->orders >= self::RTS_FROM_ORDERS && $this->returned >= self::HIGH_RTS * $this->orders;
    }
}
