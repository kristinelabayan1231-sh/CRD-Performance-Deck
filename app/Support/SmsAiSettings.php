<?php

namespace App\Support;

use App\Models\Lead;
use App\Models\Setting;
use App\Models\SmsAiCall;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * The AI follow-up agent's switches. Website-wide (Settings → SMS Reminders): which trackers it works on (Exclusive on,
 * Segmentation off by default), the monthly spend limit and what it may answer on its own. Each CRA's own: her switch
 * and shift (Settings → SMS Reminders → CRA shifts). Follow-ups go out and replies are answered every day within
 * sms_ai.hours (6 AM–10 PM), whatever her shift; her shift only times her Ready to order calls.
 */
class SmsAiSettings
{
    public const EXCLUSIVE = 'exclusive';

    public const SEGMENTATION = 'segmentation';

    /** What the AI may answer on its own; the ones left off go to the CRA (no answer from the AI). */
    public const AUTO = [
        'ready_to_order' => "Ready to order: send her promos in effect, take the pick, send the order confirmation, then Ready to order for the CRA's call",
        'later' => "No / later / still has stock: ask why if they didn't say, save the reason, follow up in 7 days or on their date",
        'opt_out' => 'Opt out / wrong number: confirm once, stop for good',
        'unclear' => 'Unclear: straight to the CRA (the hand-over text)',
    ];

    private const TRACKER_KEY = 'sms_ai.tracker.';

    private const LIMIT_KEY = 'sms_ai.monthly_limit_usd';

    private const AUTO_KEY = 'sms_ai.auto';

    /** Whether a Claude API key is set: without one the agent never runs. */
    public static function hasKey(): bool
    {
        return (string) config('services.anthropic.key') !== '';
    }

    public static function trackerOn(string $tracker): bool
    {
        $saved = Setting::value(self::TRACKER_KEY.$tracker);

        return $saved === null ? (bool) (config('sms_ai.trackers')[$tracker] ?? false) : $saved === '1';
    }

    public static function setTracker(string $tracker, bool $on, ?User $by = null): void
    {
        Setting::put(self::TRACKER_KEY.$tracker, $on ? '1' : '0', $by);
    }

    public static function monthlyLimit(): float
    {
        return (float) (Setting::value(self::LIMIT_KEY) ?? config('sms_ai.monthly_limit_usd'));
    }

    public static function setMonthlyLimit(float $dollars, ?User $by = null): void
    {
        Setting::put(self::LIMIT_KEY, (string) $dollars, $by);
    }

    public static function underLimit(): bool
    {
        return SmsAiCall::spentThisMonth() < self::monthlyLimit();
    }

    /**
     * @return list<string> keys of AUTO the AI answers on its own
     */
    public static function auto(): array
    {
        $saved = json_decode((string) Setting::value(self::AUTO_KEY), true);

        return is_array($saved) ? array_values(array_intersect(array_keys(self::AUTO), $saved)) : array_keys(self::AUTO);
    }

    /**
     * @param  list<string>  $keys
     */
    public static function setAuto(array $keys, ?User $by = null): void
    {
        Setting::put(self::AUTO_KEY, json_encode(array_values(array_intersect(array_keys(self::AUTO), $keys))), $by);
    }

    /**
     * Which tracker the CRA works on today.
     */
    public static function trackerOf(User $cra): string
    {
        return $cra->isExclusiveOn(Lead::today()) ? self::EXCLUSIVE : self::SEGMENTATION;
    }

    /**
     * Whether the agent works for this CRA now: her switch is on, her tracker's switch is on and a key is set.
     */
    public static function worksFor(?User $cra): bool
    {
        return $cra !== null && $cra->is_active && $cra->sms_ai_enabled && self::hasKey() && self::trackerOn(self::trackerOf($cra));
    }

    /**
     * Her shift (HH:MM, Manila): her own, else the default one.
     *
     * @return array{from: string, until: string}
     */
    public static function shiftOf(User $cra): array
    {
        [$from, $until] = config('sms_ai.default_shift');

        return ['from' => $cra->shift_start ?: $from, 'until' => $cra->shift_end ?: $until];
    }

    /**
     * The AI agent's hours (sms_ai.hours, every day): the window it sends texts and answers replies in, or null outside
     * it. Her shift and days off don't limit it, so no conversation waits for her.
     *
     * @return array{from: string, until: string}|null
     */
    public static function sendingWindow(User $cra, CarbonImmutable $now): ?array
    {
        $hours = self::hours();
        $time = $now->format('H:i');

        return $time < $hours['from'] || $time >= $hours['until'] ? null : $hours;
    }

    /**
     * @return array{from: string, until: string}
     */
    public static function hours(): array
    {
        [$from, $until] = config('sms_ai.hours');

        return ['from' => $from, 'until' => $until];
    }

    /** Whether the AI answers her customers' replies now: within its hours, every day. */
    public static function answersNow(User $cra, ?CarbonImmutable $now = null): bool
    {
        return self::sendingWindow($cra, $now ?? SmsSettings::now()) !== null;
    }

    /**
     * When a YES that came in at $at is due for her call: call_within_minutes into her shift (from the shift start when
     * it came in before it, the next day's when after it). Days off aren't skipped.
     */
    public static function callDueAt(User $cra, CarbonImmutable $at): CarbonImmutable
    {
        $shift = self::shiftOf($cra);
        $local = $at->timezone(config('segmentation.timezone'));
        $start = $local->setTimeFromTimeString($shift['from']);
        $end = $local->setTimeFromTimeString($shift['until']);
        $from = match (true) {
            $local->lt($start) => $start,
            $local->gte($end) => $start->addDay(),
            default => $local,
        };

        return $from->addMinutes((int) config('sms_ai.call_within_minutes'));
    }

    public static function timeLabel(string $time): string
    {
        return CarbonImmutable::createFromFormat('H:i', $time)->format('g:i A');
    }
}
