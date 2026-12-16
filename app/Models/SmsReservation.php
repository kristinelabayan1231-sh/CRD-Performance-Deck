<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\SmsReservationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A customer who will order on a later day (Reserve): their CRA picked the day to process the order (process_on) and
 * an optional note. They wait in Ready to order, their automatic follow-ups stop, and on process_on their reserve text
 * (a follow-up linked here) asks them to reply YES. Open until they order, the CRA marks them Not interested, or
 * cancels it (closed_at, closed_reason).
 */
#[Fillable(['phone_key', 'user_id', 'reserved_by', 'process_on', 'note', 'closed_at', 'closed_reason'])]
class SmsReservation extends Model
{
    /** @use HasFactory<SmsReservationFactory> */
    use HasFactory;

    public const ORDERED = 'Ordered';

    public const CANCELLED = 'Cancelled';

    public const NOT_INTERESTED = 'Not interested on the call';

    protected function casts(): array
    {
        return [
            'process_on' => 'immutable_date',
            'closed_at' => 'datetime',
        ];
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('closed_at');
    }

    /**
     * Days since process_on by $today (Y-m-d, Manila): 0 on the day, below 0 before it.
     */
    public function daysLate(?string $today = null): int
    {
        $today ??= now(config('segmentation.timezone'))->toDateString();

        return (int) round(CarbonImmutable::parse($this->process_on->toDateString())->diffInDays(CarbonImmutable::parse($today), false));
    }

    public function cra(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function reserver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reserved_by');
    }

    /** The reserve text sent on process_on. */
    public function text(): HasOne
    {
        return $this->hasOne(RestockReminder::class)->latestOfMany();
    }
}
