<?php

namespace App\Console\Commands;

use App\Models\DoNotText;
use App\Models\RestockReminder;
use App\Models\SmsReply;
use App\Models\User;
use App\Services\RestockReminders;
use App\Services\SmsAiAgent;
use App\Services\SmsSender;
use App\Services\TextedLeads;
use App\Support\SmsAiFlowSettings;
use App\Support\SmsAiSettings;
use App\Support\SmsSettings;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SendRestockSms extends Command
{
    protected $signature = 'reminders:send';

    /** Waiting replies the AI agent answers per run (the command runs every minute). */
    private const WAITING_PER_RUN = 3;

    protected $description = 'The restock text queue: on each CRA\'s schedule queue the customers of CRAs with automatic sending on, then send each CRA\'s next queued text from their phone (one a minute per phone)';

    public function handle(RestockReminders $reminders, SmsSender $sender, SmsAiAgent $agent, TextedLeads $texted): int
    {
        if (! SmsSettings::enabled()) {
            return self::SUCCESS;
        }

        $now = SmsSettings::now();

        // Automatic sending: on each CRA's days, from her send time (her own schedule or the default), the ticked customers
        // still to send today (earlier days' carried over) of CRAs who turned it on. Only phones that have confirmed a text
        // went out (SmsSender::NOT_READY).
        $autoCras = User::where('sms_auto_send', true)->where('is_active', true)->whereNotNull('sms_confirmed_at')->smsNotPaused()->get(['id', 'sms_schedule'])
            ->filter(fn (User $cra) => SmsSettings::autoSendsNow($cra, $now))->pluck('id');

        // The AI follow-up agent sends for its CRAs within its hours instead (6 AM–10 PM), whatever their own schedule says.
        $aiCras = User::where('sms_ai_enabled', true)->where('is_active', true)->whereNotNull('sms_confirmed_at')->smsNotPaused()->get()
            ->filter(fn (User $cra) => SmsAiSettings::worksFor($cra) && SmsAiSettings::sendingWindow($cra, $now) !== null)->pluck('id');
        $autoCras = $autoCras->diff($aiCras)->values();

        // Replies that came in overnight are answered first once its hours start (a few a minute); customers quiet
        // mid-order get their follow-ups; then a YES with no order by the next day gets its one nudge.
        // Each step on its own: one that fails is reported and the rest still run, so the phones keep getting their texts.
        $this->guarded(fn () => $this->answerWaitingReplies($agent, $aiCras->all()));
        // Follow-ups off (sms_reminders.follow_ups): no texts to customers quiet mid-order, no nudge after a YES.
        if (RestockReminder::followUpsOn()) {
            $this->guarded(fn () => $agent->followUpQuietOrders($aiCras->all(), self::WAITING_PER_RUN));
        }
        $nudge = SmsAiFlowSettings::nudge();
        if ($nudge['on'] && RestockReminder::followUpsOn() && $now->format('H:i') >= $nudge['at']) {
            $this->guarded(fn () => $agent->nudgeQuietYeses($aiCras->all(), self::WAITING_PER_RUN));
        }

        // Never more queued than the day's limit left (RestockReminders::queueFor): half for follow-ups and half for list
        // texts while both are waiting, today's before the last few days' carried over, then likely to reorder first; older
        // list texts wait for the CRA, late follow-ups fill the follow-up half's free room.
        foreach (User::whereIn('id', $autoCras)->get() as $cra) {
            $reminders->queueFor($cra, SmsSettings::dailyLimitFor($cra), shared: true);
        }

        // The AI agent sends as many as its pacing allows within its hours, up to the phone's daily limit. Queued texts older
        // than it sends go back to ticked so they don't hold the queue.
        foreach (User::whereIn('id', $aiCras)->get() as $cra) {
            $reminders->queueFor($cra, SmsSettings::dailyLimitFor($cra), sendsFrom: RestockReminder::followUpsOn() ? self::aiOldestDay() : null, shared: true);
        }

        // Handed to the phone but never confirmed as sent: the macro isn't set up to confirm, or the SMS failed on the phone.
        RestockReminder::where('status', RestockReminder::QUEUED)->whereNotNull('handed_at')
            ->where('handed_at', '<', now()->subMinutes(config('sms_reminders.confirm_minutes')))
            ->update(['status' => RestockReminder::FAILED, 'error' => 'The phone didn\'t confirm the text went out: check the "Send reminder" macro ends with the HTTP request in Settings → SMS Reminders.']);

        $craIds = RestockReminder::where('status', RestockReminder::QUEUED)->whereNull('handed_at')->whereNotNull('user_id')->distinct()->pluck('user_id');
        $sent = 0;

        // A disabled CRA's phone never sends; their texts go to the customer's new CRA (DisabledCraHandover).
        // A paused phone (Settings → SMS Reminders) keeps its queue until the day it sends again.
        foreach (User::whereIn('id', $craIds)->where('is_active', true)->smsNotPaused()->get() as $cra) {
            $byAi = SmsAiSettings::worksFor($cra);
            $ready = fn () => RestockReminder::where('user_id', $cra->id)->where('status', RestockReminder::QUEUED)->whereNull('handed_at')->sendable()
                ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()));

            if ($byAi) {
                // The AI agent: only within its hours, paced so the SIM isn't flagged. Follow-ups and list texts take
                // turns (aiNextKind), each by who orders most (RestockReminder::scopeOrderByPriority: ran out in the last
                // 7 days first), so new customers get their first text even with many follow-ups due.
                if (! $this->aiMaySendNow($cra, $now)) {
                    continue;
                }
                // Late follow-ups go too (queued only in the room left: RestockReminders::queueFor).
                // Follow-ups off: the backlog goes too (its share of the queue: RestockReminders::queueFor).
                $sendable = fn () => RestockReminder::followUpsOn()
                    ? $ready()->where(fn ($query) => $query->whereDate('remind_on', '>=', self::aiOldestDay())->orWhere('kind', RestockReminder::FOLLOW_UP))
                    : $ready();
                $kind = $this->aiNextKind($cra, $sendable()->distinct()->pluck('kind')->all());
                $reminder = $kind === null ? null : $sendable()->where('kind', $kind)
                    ->orderByPriorityFor(WorkingDate::realToday(), $cra)->orderBy('queued_at')->orderBy('id')->first();
            } else {
                // Each phone only in its CRA's sending windows (her own or the default ones), up to her daily limit.
                $window = SmsSettings::currentWindow($now, $cra);
                if (! $window || SmsSettings::sentToday($cra->id) >= SmsSettings::dailyLimitFor($cra)) {
                    continue;
                }

                $kind = $this->nextKind($cra, $window, $now, $ready()->distinct()->pluck('kind')->all());

                // Within the kind, today's before the ones carried over.
                $reminder = $kind === null ? null : $ready()->where('kind', $kind)->orderByDesc('remind_on')->orderBy('queued_at')->orderBy('id')->first();
            }

            if (! $reminder) {
                continue;
            }

            if (DoNotText::has($reminder->phone_key)) {
                $reminder->update(['status' => RestockReminder::SKIPPED, 'error' => 'Opted out']);

                continue;
            }

            // Orders sync every minute: a customer who ordered, said so, or talked to a CRA since isn't texted.
            if ($reason = $reminders->reasonNotToSend($reminder)) {
                $reminder->update(['status' => RestockReminder::SKIPPED, 'error' => $reason]);

                continue;
            }

            $message = $reminders->messageFor($reminder, $cra);
            $offered = $byAi ? $reminders->offeredIn($reminder) : [];
            $result = $sender->send($cra, $reminder->phone_number, $message, (string) $reminder->id);
            $attempts = $reminder->attempts + 1;

            $reminder->update(match (true) {
                // A phone marked ready by hand doesn't confirm: sent once it takes the text.
                $result === SmsSender::SENT && $cra->sms_marked_ready_by !== null => ['status' => RestockReminder::SENT, 'handed_at' => now(), 'sent_at' => now(),
                    'message' => $message, 'sms_template_id' => $reminders->sentTemplateFor($reminder)?->id, 'attempts' => $attempts, 'error' => null],
                // Sent once the phone confirms it (POST /api/sms-sent); until then it shows Sending….
                $result === SmsSender::SENT => ['handed_at' => now(), 'message' => $message,
                    'sms_template_id' => $reminders->sentTemplateFor($reminder)?->id, 'attempts' => $attempts, 'error' => null],
                // Not set up for texts: back to "to send", kept until the phone is ready.
                $result === SmsSender::NOT_READY, $result === SmsSender::PAUSED => ['status' => RestockReminder::PENDING, 'queued_at' => null, 'error' => SmsSender::explain($result)],
                $result === SmsSender::NO_ANSWER && $attempts < config('sms_reminders.max_attempts') => [
                    'attempts' => $attempts, 'next_attempt_at' => now()->addMinutes(config('sms_reminders.retry_minutes')),
                    'error' => SmsSender::explain($result)],
                default => ['status' => RestockReminder::FAILED, 'attempts' => $attempts, 'error' => SmsSender::explain($result)],
            });
            $sent += $result === SmsSender::SENT ? 1 : 0;

            // Sent without the phone confirming: the customer was texted, so their exclusive list leads are catered now.
            if ($reminder->status === RestockReminder::SENT) {
                $texted->markCatered((string) $reminder->phone_number, $reminder->lead_ids ?? []);
            }

            // A text with promos: the AI takes the customer's pick ("1") from there, as after its own promo message.
            if ($offered !== [] && $result === SmsSender::SENT) {
                $agent->offered($reminder, $offered);
            }

            if ($byAi && $result === SmsSender::SENT) {
                [$least, $most] = config('sms_ai.gap_minutes');
                Cache::put(self::aiNextKey($cra), now()->addSeconds(random_int($least * 60, $most * 60))->getTimestamp(), now()->addHour());
            }
        }

        if ($sent > 0) {
            $this->info("Handed {$sent} restock texts to the phones.");
        }

        return self::SUCCESS;
    }

    /**
     * The AI agent's replies waiting from outside its hours (the last 3 days), oldest first, up to WAITING_PER_RUN.
     *
     * @param  list<int>  $craIds
     */
    /** Runs an AI step; a failure is reported (logs) instead of stopping the run before any text is handed to a phone. */
    private function guarded(callable $step): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function answerWaitingReplies(SmsAiAgent $agent, array $craIds): void
    {
        if ($craIds === []) {
            return;
        }

        // Only replies that came in after each CRA's agent was switched on.
        $onSince = User::whereIn('id', $craIds)->whereNotNull('sms_ai_on_at')->pluck('sms_ai_on_at', 'id');
        if ($onSince->isEmpty()) {
            return;
        }

        $waiting = SmsReply::with(['reminder', 'cra'])->whereNull('ai_read_at')->whereNull('handled_at')
            ->whereNotNull('restock_reminder_id')->where('kind', '!=', SmsReply::STOP)->where('received_at', '>=', now()->subDays(3))
            ->where(fn ($query) => $onSince->each(fn ($since, int $id) => $query->orWhere(fn ($q) => $q->where('user_id', $id)->where('received_at', '>=', $since))))
            ->orderBy('received_at')->limit(self::WAITING_PER_RUN * 10)->get();

        // Those it leaves (the CRA is talking to them) wait for the CRA; a few answered a run.
        $waiting->filter(fn (SmsReply $reply) => $agent->handles($reply))->take(self::WAITING_PER_RUN)
            ->each(fn (SmsReply $reply) => $agent->answer($reply));
    }

    /**
     * Whether the AI agent may hand her phone its next text now: within its hours, past the random
     * gap after the last one, under the cap per 30 minutes and her phone's daily limit.
     */
    private function aiMaySendNow(User $cra, CarbonImmutable $now): bool
    {
        if (SmsAiSettings::sendingWindow($cra, $now) === null || (int) Cache::get(self::aiNextKey($cra), 0) > now()->getTimestamp()) {
            return false;
        }

        $lastHalfHour = RestockReminder::where('user_id', $cra->id)->where('handed_at', '>=', now()->subMinutes(30))->count();

        return $lastHalfHour < (int) config('sms_ai.per_30_minutes') && SmsSettings::sentToday($cra->id) < SmsSettings::dailyLimitFor($cra);
    }

    /**
     * Which kind the AI agent sends next for this CRA: the one with fewer handed to her phone today, so follow-ups and
     * list texts take turns; a follow-up on a tie. A kind with nothing ready leaves its turn to the other.
     *
     * @param  list<string>  $ready  kinds with a text ready to go
     */
    private function aiNextKind(User $cra, array $ready): ?string
    {
        if (count($ready) < 2) {
            return $ready[0] ?? null;
        }

        return SmsSettings::sentToday($cra->id, RestockReminder::REMINDER) < SmsSettings::sentToday($cra->id, RestockReminder::FOLLOW_UP)
            ? RestockReminder::REMINDER : RestockReminder::FOLLOW_UP;
    }

    /** The oldest day whose texts the AI agent sends: today less sms_ai.carry_days. */
    private static function aiOldestDay(): string
    {
        return WorkingDate::realToday()->subDays((int) config('sms_ai.carry_days'))->toDateString();
    }

    private static function aiNextKey(User $cra): string
    {
        return 'sms_ai.next_send.'.$cra->id;
    }

    /**
     * Which kind the phone sends next in this window: list texts and follow-ups each get half the window
     * (SmsSettings::sharePerWindow); a kind with nothing waiting leaves its share to the other. The kind further behind
     * its share goes first, so the two take turns. Null when the window's texts are all sent.
     *
     * @param  array{from: string, until: string}  $window
     * @param  list<string>  $waiting  kinds with a text ready to go
     */
    private function nextKind(User $cra, array $window, CarbonImmutable $now, array $waiting): ?string
    {
        $windowStart = $now->setTimeFromTimeString($window['from'])->utc();
        $sent = RestockReminder::where('user_id', $cra->id)->where('handed_at', '>=', $windowStart)
            ->selectRaw('kind, count(*) as total')->groupBy('kind')->pluck('total', 'kind');
        $share = SmsSettings::sharePerWindow($cra);

        if ($sent->sum() >= array_sum($share)) {
            return null;
        }

        return collect($share)
            ->filter(fn (int $slots, string $kind) => in_array($kind, $waiting, true)
                && (($sent[$kind] ?? 0) < $slots || array_diff($waiting, [$kind]) === []))
            ->sortBy(fn (int $slots, string $kind) => ($sent[$kind] ?? 0) / max(1, $slots))
            ->keys()->first();
    }
}
