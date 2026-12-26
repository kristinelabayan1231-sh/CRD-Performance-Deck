<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer's feedback survey (SmsSurveys): waiting for Sunday, then Q1 rating + Q2 how long (first text), then Q3–Q5
 * OO/HINDI (second text), then a thank-you. $weeks: A) under a week B) 1–2 weeks C) 3–4 weeks D) over a month.
 */
#[Fillable(['phone_key', 'phone_number', 'user_id', 'restock_reminder_id', 'product_id', 'sms_reply_id', 'status', 'rating', 'weeks',
    'followed_use', 'noticed_change', 'wants_call', 'asked_again', 'first_sent_at', 'second_sent_at', 'answered_at'])]
class SmsSurvey extends Model
{
    /** Feedback came in: it waits for the next Sunday. */
    public const WAITING = 'waiting';

    /** Questions 1 and 2 sent; waiting for their answer. */
    public const FIRST_SENT = 'first_sent';

    /** Questions 3 to 5 sent; waiting for their answer. */
    public const SECOND_SENT = 'second_sent';

    /** All answered (as far as they did) and thanked. */
    public const DONE = 'done';

    /** No answer within SmsSurveys::EXPIRES_DAYS: closed, answers so far kept. */
    public const NO_ANSWER = 'no_answer';

    /** They replied STOP. */
    public const CANCELLED = 'cancelled';

    /** Sent and waiting for an answer. */
    public const ASKING = [self::FIRST_SENT, self::SECOND_SENT];

    public const WEEKS = ['A' => 'under a week', 'B' => '1–2 weeks', 'C' => '3–4 weeks', 'D' => 'over a month'];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'followed_use' => 'boolean',
            'noticed_change' => 'boolean',
            'wants_call' => 'boolean',
            'asked_again' => 'boolean',
            'first_sent_at' => 'datetime',
            'second_sent_at' => 'datetime',
            'answered_at' => 'datetime',
        ];
    }

    /**
     * The survey a customer's next reply answers, if any.
     */
    public static function askingFor(string $phoneKey): ?self
    {
        return static::where('phone_key', $phoneKey)->whereIn('status', self::ASKING)->latest('id')->first();
    }

    /**
     * Waiting or asking: a customer has one at a time.
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', [self::WAITING, ...self::ASKING]);
    }

    public function cra(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function reminder(): BelongsTo
    {
        return $this->belongsTo(RestockReminder::class, 'restock_reminder_id');
    }

    /**
     * Their answers so far, for the chat: "Rating 2/5 · 1–2 weeks · used right: yes · noticed a change: no · wants a call: yes".
     */
    public function answersLine(): string
    {
        $yesNo = fn (?bool $answer) => $answer === null ? null : ($answer ? 'yes' : 'no');

        return collect([
            $this->rating ? 'Rating '.$this->rating.'/5' : null,
            $this->weeks ? 'used '.self::WEEKS[$this->weeks] : null,
            $yesNo($this->followed_use) ? 'used it right: '.$yesNo($this->followed_use) : null,
            $yesNo($this->noticed_change) ? 'noticed a change: '.$yesNo($this->noticed_change) : null,
            $yesNo($this->wants_call) ? 'wants a call: '.$yesNo($this->wants_call) : null,
        ])->filter()->join(' · ') ?: 'no answers';
    }
}
