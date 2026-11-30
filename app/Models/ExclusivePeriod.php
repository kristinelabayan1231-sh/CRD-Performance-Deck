<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An earlier stint of a CRA on the Exclusive Lead Tracker, lead days $starts_on to $ends_on. The current or planned stint
 * is on the user (exclusive_from / exclusive_until); moving the CRA in again files the ended one here.
 */
#[Fillable(['user_id', 'starts_on', 'ends_on'])]
class ExclusivePeriod extends Model
{
    /**
     * isExclusiveOn() reads every CRA's stints from a short cache: a change shows straight away.
     */
    protected static function booted(): void
    {
        static::saved(fn () => User::refreshExclusiveStints());
        static::deleted(fn () => User::refreshExclusiveStints());
    }

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
