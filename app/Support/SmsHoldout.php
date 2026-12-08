<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * The comparison group (sms_reminders.holdout): between its days, a fixed share of customers get no list text, picked by
 * their number so the same customers are held back every day. Their orders against the texted customers' show what the
 * texts really bring in (AI Performance). Follow-ups only follow texts sent, so they get none either.
 */
class SmsHoldout
{
    /** The error of a list text held back. */
    public const REASON = 'Held back to measure the texts (comparison group)';

    /** Whether the holdout runs on $day (Manila). */
    public static function activeOn(CarbonImmutable $day): bool
    {
        $holdout = config('sms_reminders.holdout');
        $date = $day->toDateString();

        return (int) $holdout['percent'] > 0 && $date >= (string) $holdout['from'] && $date <= (string) $holdout['until'];
    }

    /** Whether this customer is in the comparison group (whatever the day). */
    public static function inGroup(string $phoneKey): bool
    {
        return crc32('sms-holdout:'.$phoneKey) % 100 < (int) config('sms_reminders.holdout.percent');
    }

    /** Whether the customer's list text on $day is held back. */
    public static function holds(string $phoneKey, CarbonImmutable $day): bool
    {
        return self::activeOn($day) && self::inGroup($phoneKey);
    }
}
