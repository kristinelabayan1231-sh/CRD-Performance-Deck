<?php

namespace App\Services;

use App\Models\DoNotText;
use App\Models\RestockReminder;
use App\Models\SmsReply;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What a customer's reply does to their automatic follow-ups (the ones the 10:05 PM check adds; a follow-up the CRA
 * scheduled is theirs and stays):
 *  - already ordered, not interested, yes (Ready to order: the CRA calls them): the waiting ones are cancelled and the
 *    9 PM check adds no more;
 *  - later: the next one moves to the day they named (else 7 days on), or is added for it;
 *  - still has stock: the same when they named a day, else their follow-ups stay on day 3, 7 and 14.
 * The reply keeps what was done (action), shown in their conversation. The reply still waits for the CRA's answer.
 */
class SmsReplyFollowUps
{
    /** Why follow-ups stop after a YES. */
    public const SAID_YES = 'Said yes (Ready to order)';

    /** A customer with stock left is texted this many days before it runs out, at most MAX_STOCK_DAYS from now. */
    private const STOCK_LEAD_DAYS = 3;

    private const MAX_STOCK_DAYS = 180;

    /** How many days on a follow-up may move when its day already has a text for the customer. */
    private const FREE_DAY_TRIES = 7;

    /**
     * The day to text a customer who said how many they have left ("may 3 bottle pa"): a few days before they run out,
     * never before tomorrow. Null without a number, or for a product with no consumption days.
     */
    public static function stockDay(?int $piecesLeft, ?int $daysEach, CarbonImmutable $today): ?CarbonImmutable
    {
        return $piecesLeft && $daysEach
            ? $today->addDays(max(1, min(self::MAX_STOCK_DAYS, $piecesLeft * $daysEach - self::STOCK_LEAD_DAYS)))
            : null;
    }

    public function apply(SmsReply $reply): void
    {
        $text = $reply->reminder;
        if (! $text || ! in_array($reply->kind, [...SmsReply::STOPS_FOLLOW_UPS, SmsReply::HAS_STOCK, SmsReply::LATER], true)) {
            return;
        }

        $waiting = RestockReminder::where('phone_key', $reply->phone_key)->followUpsToSend()->whereNull('handed_at')
            ->orderBy('remind_on')->get();
        $automatic = $waiting->whereNull('scheduled_by')->values();

        // Follow-ups off: a "later" or "still has stock" sets none; what was waiting from before is cancelled.
        $action = match (true) {
            in_array($reply->kind, SmsReply::STOPS_FOLLOW_UPS, true) => $this->stop($automatic, $reply),
            ! RestockReminder::followUpsOn() => $automatic->isEmpty() ? null : $this->stop($automatic, $reply),
            default => $this->move($automatic, $waiting, $text, $reply),
        };

        $reply->update(['action' => $action]);
    }

    /**
     * Cancel the automatic follow-ups still waiting.
     *
     * @param  Collection<int, RestockReminder>  $automatic
     */
    private function stop(Collection $automatic, SmsReply $reply): string
    {
        $reason = match ($reply->kind) {
            SmsReply::ORDERED => 'Said they already ordered',
            SmsReply::YES => self::SAID_YES,
            SmsReply::LATER, SmsReply::HAS_STOCK => 'Follow-ups are off',
            default => 'Said they\'re not interested',
        };
        RestockReminder::whereIn('id', $automatic->modelKeys())->update(['status' => RestockReminder::SKIPPED, 'error' => $reason, 'queued_at' => null]);

        return 'Automatic follow-ups stopped';
    }

    /**
     * Move the next automatic follow-up to the customer's day (the others after it are cancelled), or add one for it
     * when none is waiting. A follow-up the CRA scheduled stays as it is.
     *
     * @param  Collection<int, RestockReminder>  $automatic
     * @param  Collection<int, RestockReminder>  $waiting
     */
    private function move(Collection $automatic, Collection $waiting, RestockReminder $text, SmsReply $reply): ?string
    {
        $note = $reply->kind === SmsReply::HAS_STOCK ? 'Said they still have stock' : 'Asked to be texted later';
        $next = $automatic->first();

        // Still has stock with no day of their own: the follow-ups stay on schedule (the 10:05 PM check adds the next one).
        if ($reply->follow_up_on === null) {
            return $next ? 'Follow-ups stay on schedule ('.$next->remind_on->format('M j').')' : 'Follow-ups stay on schedule';
        }

        if ($next) {
            $day = $this->freeDay($reply->phone_key, $reply->follow_up_on, $next->id);
            $next->update(['remind_on' => $day->toDateString(), 'status' => RestockReminder::PENDING, 'queued_at' => null, 'note' => $note]);
            RestockReminder::whereIn('id', $automatic->skip(1)->modelKeys())
                ->update(['status' => RestockReminder::SKIPPED, 'error' => 'Moved to '.$day->format('M j'), 'queued_at' => null]);

            return 'Next follow-up moved to '.$day->format('M j');
        }

        if ($waiting->isNotEmpty()) {
            return 'Kept the follow-up scheduled for '.$waiting->first()->remind_on->format('M j');
        }

        if (DoNotText::has($reply->phone_key)) {
            return null;
        }

        $day = $this->freeDay($reply->phone_key, $reply->follow_up_on);
        RestockReminder::create([
            ...$text->only(['phone_key', 'phone_number', 'customer_name', 'product_id', 'products', 'covers', 'customer_type', 'run_out_on', 'user_id']),
            'remind_on' => $day->toDateString(),
            'kind' => RestockReminder::FOLLOW_UP,
            'follow_up_number' => min(RestockReminder::MAX_FOLLOW_UPS, $text->follow_up_number + 1),
            'note' => $note,
            'status' => RestockReminder::PENDING,
        ]);

        return 'Follow-up added for '.$day->format('M j');
    }

    /**
     * $day, or the next day with no other text for the customer (one text a customer a day).
     */
    private function freeDay(string $phoneKey, CarbonImmutable $day, ?int $except = null): CarbonImmutable
    {
        $taken = RestockReminder::where('phone_key', $phoneKey)->when($except, fn ($query) => $query->whereKeyNot($except))
            ->whereDate('remind_on', '>=', $day->toDateString())->pluck('remind_on')
            ->map(fn ($on) => substr((string) $on, 0, 10))->flip();

        for ($try = 0; $try < self::FREE_DAY_TRIES && isset($taken[$day->toDateString()]); $try++) {
            $day = $day->addDay();
        }

        return $day;
    }
}
