<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CRA Gross Sales & IBSC: a CRA's Gross Sales and Net Income for a month as typed on the page (empty = not filled).
 * No longer typed in: the page keeps these figures for the months Actual Income took from the CRD Sales Report sheet;
 * every other month comes from Actual Income.
 */
#[Fillable(['month', 'user_id', 'gross', 'net', 'updated_by'])]
class CraGrossSale extends Model
{
    protected function casts(): array
    {
        return ['month' => 'immutable_date', 'user_id' => 'integer', 'gross' => 'float', 'net' => 'float'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
