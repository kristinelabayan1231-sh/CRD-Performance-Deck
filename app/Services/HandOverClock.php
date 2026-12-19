<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\SmsReply;
use App\Models\User;
use App\Support\SmsAiSettings;
use App\Support\SmsSettings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Hand-overs nobody can miss: customers waiting on their CRA (a YES on Ready to order, or a reply the AI handed to her,
 * Needs an answer), timed in minutes of her shift. At sms_ai.escalation.ring_again_minutes her bell rings again; at
 * team_minutes it is overdue and goes to the supervisors picked in Settings → SMS Reminders, who can remind her.
 *
 * The clock stops when the reply is answered (Mark answered, a typed text for a non-YES reply, Create order, reordered,
 * reserved, Not interested), or for any reply when she typed to them, called them for 10 s or more, or they ordered.
 * Only replies from the last escalation.days count, so an old backlog doesn't ring.
 */
class HandOverClock
{
    /** Supervisors who get overdue hand-overs (a JSON list of user ids). */
    public const ESCALATE_TO = 'sms_reminders.escalate_to';

    public static function ringAgainMinutes(): int
    {
        return (int) config('sms_ai.escalation.ring_again_minutes');
    }

    public static function teamMinutes(): int
    {
        return (int) config('sms_ai.escalation.team_minutes');
    }

    /**
     * The customers waiting on $craId (null = every CRA), longest wait first: one row per customer, from their oldest
     * open reply.
     *
     * @return Collection<int, array{phone_key: string, name: string, cra: ?User, since: CarbonImmutable, minutes: int, yes: bool, reminded: bool, text: string}>
     */
    public function waiting(?int $craId = null, ?CarbonImmutable $now = null): Collection
    {
        $now ??= SmsSettings::now();
        $replies = self::open()
            ->when($craId, fn (Builder $query) => $query->where('user_id', $craId))
            ->where('received_at', '>=', $now->subDays((int) config('sms_ai.escalation.days'))->utc())
            ->with(['reminder:id,customer_name', 'cra'])
            ->orderBy('received_at')
            ->get(['id', 'user_id', 'restock_reminder_id', 'phone_key', 'body', 'kind', 'received_at', 'reminded_at']);

        return $replies->groupBy('phone_key')->map(function (Collection $mine) use ($now) {
            $first = $mine->first();
            $since = CarbonImmutable::parse($first->received_at);

            return [
                'phone_key' => (string) $first->phone_key,
                'name' => $mine->map(fn (SmsReply $reply) => $reply->reminder?->customer_name)->filter()->first() ?: (string) $first->phone_key,
                'cra' => $first->cra,
                'since' => $since,
                'minutes' => $first->cra ? self::shiftMinutes($first->cra, $since, $now) : 0,
                'yes' => $mine->contains('kind', SmsReply::YES),
                'reminded' => $mine->contains(fn (SmsReply $reply) => $reply->reminded_at !== null),
                'text' => (string) $mine->last()->body,
            ];
        })->sortByDesc('minutes')->values();
    }

    /**
     * Open replies whose clock still runs: not answered and not STOP, nothing done since (no typed text, no call of 10 s
     * or more, no order).
     *
     * @return Builder<SmsReply>
     */
    public static function open(): Builder
    {
        return SmsReply::needsAnswer()
            ->whereNotExists(fn (QueryBuilder $query) => $query->select(DB::raw(1))->from('sms_messages')
                ->join('restock_reminders', 'restock_reminders.id', '=', 'sms_messages.restock_reminder_id')
                ->whereColumn('restock_reminders.phone_key', 'sms_replies.phone_key')
                ->whereNotNull('sms_messages.sent_by')->where('sms_messages.is_ai', false)
                ->whereColumn('sms_messages.sent_at', '>', 'sms_replies.received_at'))
            ->whereNotExists(fn (QueryBuilder $query) => $query->select(DB::raw(1))->from('call_recordings')
                ->whereColumn('call_recordings.phone_key', 'sms_replies.phone_key')
                ->where('call_recordings.duration_seconds', '>=', 10)
                ->whereColumn('call_recordings.called_at', '>', 'sms_replies.received_at'))
            ->whereNotExists(fn (QueryBuilder $query) => $query->select(DB::raw(1))->from('pancake_orders')
                ->whereColumn('pancake_orders.phone_key', 'sms_replies.phone_key')
                ->where(fn (QueryBuilder $q) => $q->whereNull('pancake_orders.status')->orWhereNotIn('pancake_orders.status', [6, 7]))
                ->whereColumn('pancake_orders.ordered_at', '>', 'sms_replies.received_at'));
    }

    /**
     * Minutes of $cra's shift between $from and $to (Manila days, days off not skipped): a reply after her shift
     * starts counting at her next one.
     */
    public static function shiftMinutes(User $cra, CarbonInterface $from, CarbonInterface $to): int
    {
        $tz = config('segmentation.timezone');
        $from = CarbonImmutable::instance($from)->timezone($tz);
        $to = CarbonImmutable::instance($to)->timezone($tz);
        $shift = SmsAiSettings::shiftOf($cra);
        $minutes = 0;

        for ($day = $from->startOfDay(); $day->lte($to); $day = $day->addDay()) {
            $start = max($day->setTimeFromTimeString($shift['from']), $from);
            $end = min($day->setTimeFromTimeString($shift['until']), $to);
            if ($end->gt($start)) {
                $minutes += (int) $start->diffInMinutes($end);
            }
        }

        return $minutes;
    }

    /**
     * "42 min", "1 h 25 min".
     */
    public static function label(int $minutes): string
    {
        return $minutes < 60 ? "{$minutes} min" : intdiv($minutes, 60).' h'.($minutes % 60 ? ' '.($minutes % 60).' min' : '');
    }

    /**
     * The clock's colour: ok (grey), soon (gold, ring again) or late (red, overdue).
     */
    public static function state(int $minutes): string
    {
        return match (true) {
            $minutes >= self::teamMinutes() => 'late',
            $minutes >= self::ringAgainMinutes() => 'soon',
            default => 'ok',
        };
    }

    /**
     * The supervisors overdue hand-overs go to.
     *
     * @return list<int>
     */
    public static function escalateTo(): array
    {
        return array_values(array_map('intval', (array) json_decode((string) Setting::value(self::ESCALATE_TO, '[]'), true)));
    }

    public static function escalatesTo(User $user): bool
    {
        return in_array($user->id, self::escalateTo(), true);
    }

    /**
     * A supervisor's "Remind CRA": her bell rings again with "<supervisor> is waiting on <customer>".
     */
    public function remind(string $phoneKey, User $by): int
    {
        return self::open()->where('phone_key', $phoneKey)->update(['reminded_at' => now(), 'reminded_by' => $by->id]);
    }
}
