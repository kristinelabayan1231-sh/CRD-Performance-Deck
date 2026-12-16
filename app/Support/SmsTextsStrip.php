<?php

namespace App\Support;

use App\Models\RestockReminder;
use App\Models\SmsMessage;
use App\Models\SmsReply;
use App\Models\User;
use App\Services\ExclusiveLeads;
use App\Services\RestockReminders;
use App\Services\SmsConversations;
use App\Services\SmsSender;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The Exclusive Lead Tracker's "Texts sent" strip, the same on each of its screens: one CRA's texts on a day (sent of
 * the limit, split first texts / follow-ups / AI replies, the queue, failed, replies in) with the sending controls of
 * SmsSendBar on today, and for supervisors who see every CRA's texts the same figures per CRA with their phone's state.
 */
class SmsTextsStrip
{
    /**
     * The strip for whose texts are shown on $day, or null when nobody's texts apply (see SmsSendBar::for).
     *
     * @return array{bar: array<string, mixed>, day: CarbonImmutable, isToday: bool, figures: array<string, mixed>, byCra: list<array<string, mixed>>}|null
     */
    public static function for(User $viewer, ?User $cra, CarbonImmutable $day): ?array
    {
        $bar = SmsSendBar::for($viewer, $cra);
        if (! $bar) {
            return null;
        }

        $isToday = $day->isSameDay(WorkingDate::realToday());
        $byCra = $viewer->can('sms_reminders.view_all')
            ? app(ExclusiveLeads::class)->cras()->map(fn (User $each) => ['cra' => $each, ...self::figures($each, $day, $isToday)])->values()->all()
            : [];

        return [
            'bar' => $bar,
            'day' => $day,
            'isToday' => $isToday,
            'figures' => self::figures($bar['cra'], $day, $isToday),
            'byCra' => $byCra,
        ];
    }

    /**
     * One CRA's texts on $day: handed to the phone that day and not failed (first texts and follow-ups by number), the AI's replies,
     * customers who replied, and on today the queue, replies still to answer; failed and the phone's state.
     *
     * @return array{limit: int, sent: int, first: int, followUps: int, followUpsByNumber: array<int, int>, ai: int, queue: int, failed: int, repliesIn: int, needAnswer: int, goOutBy: ?string, phone: array{state: string, since: ?CarbonImmutable}}
     */
    public static function figures(User $cra, CarbonImmutable $day, bool $isToday): array
    {
        $from = $day->timezone(config('segmentation.timezone'))->startOfDay()->utc();
        $until = $from->addDay();
        $handedOn = fn (Builder $query) => $query->where(fn (Builder $q) => $q->whereBetween('handed_at', [$from, $until])
            ->orWhere(fn (Builder $q) => $q->whereNull('handed_at')->whereBetween('sent_at', [$from, $until])));

        // Handed to the phone that day and not failed: as the Sent list counts them.
        $sentByKind = RestockReminder::where('user_id', $cra->id)->where($handedOn)->where('status', '!=', RestockReminder::FAILED)
            ->selectRaw('kind, follow_up_number, count(*) as total')->groupBy('kind', 'follow_up_number')->get();
        $first = (int) $sentByKind->where('kind', RestockReminder::REMINDER)->sum('total');
        $followUpsByNumber = $sentByKind->where('kind', RestockReminder::FOLLOW_UP)
            ->mapWithKeys(fn ($row) => [(int) $row->follow_up_number => (int) $row->total])->sortKeys()->all();

        $counts = app(RestockReminders::class)->dayCounts($day, $cra->id);
        $lastWindow = collect(SmsSettings::scheduleFor($cra)['windows'])->sortBy('until')->last();

        return [
            'limit' => SmsSettings::dailyLimitFor($cra),
            'sent' => $first + array_sum($followUpsByNumber),
            'first' => $first,
            'followUps' => array_sum($followUpsByNumber),
            'followUpsByNumber' => $followUpsByNumber,
            'ai' => SmsMessage::where('phone_user_id', $cra->id)->where('is_ai', true)->whereBetween('sent_at', [$from, $until])->count(),
            'queue' => $isToday ? $counts['toSend'] : 0,
            'failed' => $counts['failed'],
            'repliesIn' => SmsReply::where('user_id', $cra->id)->whereBetween('received_at', [$from, $until])->distinct()->count('phone_key'),
            'needAnswer' => $isToday ? app(SmsConversations::class)->toAnswerCount($cra->id) : 0,
            'goOutBy' => $lastWindow ? SmsSettings::timeLabel($lastWindow['until']) : null,
            'phone' => self::phone($cra, $from),
        ];
    }

    /**
     * The CRA's phone: no link, not marked ready, not confirming (the texts handed to it since its last confirmed one
     * failed: since the first of those, this day), or confirming.
     *
     * @return array{state: string, since: ?CarbonImmutable}
     */
    private static function phone(User $cra, CarbonImmutable $dayStart): array
    {
        if (SmsSender::linkFor($cra) === null) {
            return ['state' => 'unlinked', 'since' => null];
        }
        if ($cra->sms_confirmed_at === null) {
            return ['state' => 'not_ready', 'since' => null];
        }

        $lastConfirmed = RestockReminder::where('user_id', $cra->id)->where('sent_at', '>=', $dayStart->subDays(7))->max('sent_at');
        $failingSince = RestockReminder::where('user_id', $cra->id)->where('status', RestockReminder::FAILED)->whereNotNull('handed_at')
            ->where('handed_at', '>=', $dayStart)->when($lastConfirmed, fn (Builder $query) => $query->where('handed_at', '>', $lastConfirmed))
            ->min('handed_at');

        return $failingSince
            ? ['state' => 'failing', 'since' => CarbonImmutable::parse($failingSince)->timezone(config('segmentation.timezone'))]
            : ['state' => 'ok', 'since' => null];
    }
}
