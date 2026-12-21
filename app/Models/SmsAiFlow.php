<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where the AI follow-up agent is with a customer while it takes an order or asks why they won't order
 * (SmsAiOrderFlow). $offered: the promos sent, numbered as in the text; $items: the order being confirmed; $form: the
 * order form from their last Pancake order (address, items, shipping); changes: how many changes to the confirmation it
 * took (read it with getAttribute: Eloquent has its own $changes); follow_ups: texts sent while they went quiet mid-order
 * (SmsAiAgent::followUpQuietOrders, reset by their next reply). A flow untouched for EXPIRES_DAYS is over.
 *
 * @property list<array{number: int, promo_id: int, name: string, price: int, quantity: int}>|null $offered
 * @property list<array{product_id: ?int, name: string, quantity: int, total: int, promo: ?string}>|null $items
 * @property array<string, mixed>|null $form
 */
#[Fillable(['phone_key', 'user_id', 'restock_reminder_id', 'product_id', 'stage', 'offered', 'items', 'form', 'changes', 'order_draft_id', 'sms_decline_reason_id', 'note', 'follow_ups', 'followed_up_at'])]
class SmsAiFlow extends Model
{
    /** Promos sent; waiting for their pick. */
    public const OFFERED = 'offered';

    /** No promo in effect (or they didn't want one): asked if they'll order the same as their last order. */
    public const ASKED_SAME = 'asked_same';

    /** Order confirmation sent; waiting for their YES. */
    public const CONFIRMING = 'confirming';

    /** They confirmed: the draft waits in Ready to order for the CRA's call. */
    public const CONFIRMED = 'confirmed';

    /** Asked why they won't order. */
    public const REASON_ASKED = 'reason_asked';

    /** Asked once what they meant; unclear again goes to the CRA. */
    public const ASKED_UNCLEAR = 'asked_unclear';

    /** Given to the CRA ($note says why): the AI no longer answers this customer. */
    public const HANDED_OVER = 'handed_over';

    /** The reason saved or the answer given: the AI is done with this exchange. */
    public const DONE = 'done';

    /** They replied STOP (opted out at once): asked why, 1) may stock pa 2) hindi na kailangan 3) iba pa. */
    public const STOP_ASKED = 'stop_asked';

    /** Stages the customer's next reply continues. */
    public const OPEN = [self::OFFERED, self::ASKED_SAME, self::CONFIRMING, self::REASON_ASKED, self::ASKED_UNCLEAR, self::STOP_ASKED];

    /** $note while the AI asked which promo after a plain "yes" to the list (asked once). */
    public const ASKED_PICK = 'Asked which promo';

    /** Stages of taking an order: a hand-over from one waits in Ready to order. */
    public const ORDERING = [self::OFFERED, self::ASKED_SAME, self::CONFIRMING];

    public const EXPIRES_DAYS = 3;

    protected function casts(): array
    {
        return [
            'offered' => 'array',
            'items' => 'array',
            'form' => 'array',
            'changes' => 'integer',
            'follow_ups' => 'integer',
            'followed_up_at' => 'datetime',
        ];
    }

    /**
     * The customer's flow their next reply continues, if any.
     */
    public static function openFor(string $phoneKey): ?self
    {
        return self::where('phone_key', $phoneKey)->whereIn('stage', self::OPEN)->where('updated_at', '>=', now()->subDays(self::EXPIRES_DAYS))->latest('id')->first();
    }

    /**
     * Flows of customers who wrote back. A list text with promos opens a flow too (SmsAiAgent::offered), so their "1" is
     * read as a pick; until they reply they aren't ordering, only texted.
     *
     * @param  Builder<SmsAiFlow>  $query
     */
    public function scopeAnswered(Builder $query): void
    {
        $query->whereExists(SmsReply::selectRaw('1')->whereColumn('sms_replies.phone_key', 'sms_ai_flows.phone_key')
            ->where(fn (Builder $reply) => $reply->whereColumn('sms_replies.restock_reminder_id', 'sms_ai_flows.restock_reminder_id')
                ->orWhereColumn('sms_replies.received_at', '>=', 'sms_ai_flows.created_at')));
    }

    public function cra(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** The text the customer first answered (their number and name). */
    public function reminder(): BelongsTo
    {
        return $this->belongsTo(RestockReminder::class, 'restock_reminder_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(OrderDraft::class, 'order_draft_id');
    }

    /**
     * The flow as the order flow reads it (SmsAiOrderFlow::step).
     *
     * @return array{stage: ?string, offered: list<array<string, mixed>>, items: list<array<string, mixed>>, form: ?array<string, mixed>, changes: int, reason_id: ?int, note: ?string}
     */
    public function state(): array
    {
        return ['stage' => $this->stage, 'offered' => $this->offered ?? [], 'items' => $this->items ?? [], 'form' => $this->form,
            'changes' => (int) $this->getAttribute('changes'), 'reason_id' => $this->sms_decline_reason_id, 'note' => $this->note];
    }

    /** The order's total in pesos, before shipping. */
    public function total(): int
    {
        return (int) collect($this->items ?? [])->sum('total');
    }
}
