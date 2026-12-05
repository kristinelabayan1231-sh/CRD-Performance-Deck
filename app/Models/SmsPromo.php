<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A CRA's own promo for a product, e.g. "2 bottles + 1 free" for ₱899 (quantity 3 = the bottles in the order). Only
 * promos in effect (is_active) are offered by the AI follow-up agent (SmsPromos); one CRA's promos never change
 * another's.
 */
#[Fillable(['user_id', 'product_id', 'name', 'price', 'quantity', 'is_active', 'updated_by'])]
class SmsPromo extends Model
{
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'quantity' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** The CRA whose promo this is. */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Promos the AI may offer.
     *
     * @param  Builder<SmsPromo>  $query
     */
    public function scopeInEffect(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** The price as it goes out in a text: "P1,399" (the ₱ sign would make every SMS part 70 characters). */
    public function priceForText(): string
    {
        return 'P'.number_format($this->price);
    }
}
