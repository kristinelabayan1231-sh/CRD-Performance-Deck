<?php

namespace App\Models;

use App\Support\SmsReplyReader;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

/**
 * A text a customer sent to a CRA's phone, passed on by its "Forward replies" macro (POST /api/sms-replies).
 * YES means they want to reorder, STOP puts the number on the do-not-text list. Other replies are read by
 * SmsReplyReader (still has stock, already ordered, later, not interested, wrong number) and their follow-ups changed by
 * SmsReplyFollowUps: follow_up_on is the day the customer asked to be texted again, action what the app did.
 */
#[Fillable(['user_id', 'restock_reminder_id', 'phone_key', 'phone_number', 'body', 'kind', 'follow_up_on', 'action', 'received_at', 'handled_at', 'handled_by', 'ai_category', 'ai_summary', 'ai_read_at', 'reminded_at', 'reminded_by'])]
class SmsReply extends Model
{
    public const YES = 'yes';

    public const STOP = 'stop';

    public const OTHER = 'other';

    public const HAS_STOCK = 'has_stock';

    public const ORDERED = 'ordered';

    public const LATER = 'later';

    public const NOT_INTERESTED = 'not_interested';

    public const WRONG_NUMBER = 'wrong_number';

    /**
     * Replies after which no automatic follow-up goes out. A YES puts them on Ready to order, where the CRA calls to
     * confirm the order; a later "still has stock" or "later" reply brings follow-ups back (RestockReminders::stoppedSince).
     */
    public const STOPS_FOLLOW_UPS = [self::ORDERED, self::NOT_INTERESTED, self::YES];

    /** Kind => [label, badge classes]. */
    public const KINDS = [
        self::YES => ['Wants to reorder', 'bg-[#d4edbc] text-[#11734b]'],
        self::STOP => ['Opted out', 'bg-[#e6e6e6] text-[#3d3d3d]'],
        self::OTHER => ['Needs an answer', 'bg-[#dde9f7] text-[#1a4f8c]'],
        self::HAS_STOCK => ['Still has stock', 'bg-[#fff4cc] text-[#5c4100]'],
        self::ORDERED => ['Says they ordered', 'bg-[#d4edbc] text-[#11734b]'],
        self::LATER => ['Later', 'bg-[#fff4cc] text-[#5c4100]'],
        self::NOT_INTERESTED => ['Not interested', 'bg-[#e6e6e6] text-[#3d3d3d]'],
        self::WRONG_NUMBER => ['Wrong number?', 'bg-[#fde0e0] text-[#a3271f]'],
    ];

    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'reminded_at' => 'datetime',
            'handled_at' => 'datetime',
            'follow_up_on' => 'immutable_date',
            'ai_read_at' => 'datetime',
        ];
    }

    /** How long a reply to a test text (Settings → SMS Reminders) is still saved. */
    private const TEST_HOURS = 24;

    /**
     * A test text went from $craId's phone to $phoneKey: its reply is saved for a day, so the setup can be checked.
     */
    public static function rememberTest(string $phoneKey, int $craId): void
    {
        Cache::put('sms_reminders.test.'.$phoneKey, $craId, now()->addHours(self::TEST_HOURS));
    }

    /**
     * The CRA whose phone sent $phoneKey a test text in the last day, if any.
     */
    public static function testCraFor(string $phoneKey): ?int
    {
        $craId = Cache::get('sms_reminders.test.'.$phoneKey);

        return $craId ? (int) $craId : null;
    }

    /**
     * Customers' replies not answered yet. Replies to test texts (no reminder) and opt-outs never count.
     */
    public function scopeNeedsAnswer(Builder $query): void
    {
        $query->whereNotNull('restock_reminder_id')->whereNull('handled_at')->where('kind', '!=', self::STOP);
    }

    /**
     * Customers who replied YES and haven't been handled yet (the CRA still has to call them).
     */
    public function scopeWantsToReorder(Builder $query): void
    {
        $query->needsAnswer()->where('kind', self::YES);
    }

    public function cra(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** The supervisor who pressed Remind CRA (HandOverClock). */
    public function remindedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reminded_by');
    }

    public function reminder(): BelongsTo
    {
        return $this->belongsTo(RestockReminder::class, 'restock_reminder_id');
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    /**
     * What a reply means (SmsReplyReader): STOP, YES, still has stock, already ordered, later, not interested, wrong
     * number, or other (needs the CRA's answer).
     */
    public static function kindOf(string $body): string
    {
        return SmsReplyReader::kindOf($body);
    }

    /**
     * The reply's label: "Still has stock", "Later · Dec 15".
     */
    public function kindLabel(): string
    {
        $label = self::KINDS[$this->kind][0] ?? $this->kind;

        return $this->kind === self::LATER && $this->follow_up_on ? $label.' · '.$this->follow_up_on->format('M j') : $label;
    }

    public function kindClasses(): string
    {
        return self::KINDS[$this->kind][1] ?? '';
    }
}
