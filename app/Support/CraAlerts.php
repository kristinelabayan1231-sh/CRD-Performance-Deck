<?php

namespace App\Support;

use App\Models\SmsReply;
use App\Models\User;
use App\Services\CustomerReassignment;
use App\Services\HandOverClock;
use App\Services\SmsConversations;
use App\Services\SmsReservations;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Sound alerts in the top bar: what each CRA is waiting on (customers ready to order, replies needing an answer, the
 * phone failing, reserved orders due, own customers open for claim), read by the once-a-minute alerts check, and each
 * user's own sound settings. Hand-overs (HandOverClock) always ring, whatever the settings: a customer waiting 30 min
 * of her shift ("waiting"), a supervisor's Remind CRA ("reminded"), and for the supervisors picked in Settings → SMS
 * Reminders, customers overdue on any CRA ("overdue").
 */
class CraAlerts
{
    /**
     * The alerts, most urgent first: when several go up in one check only the first one's sound plays.
     */
    public const KINDS = ['ready', 'answer', 'phone', 'reserved', 'claim'];

    /**
     * Hand-over alerts that can't be switched off, most urgent first (before KINDS).
     */
    public const ALWAYS = ['overdue', 'reminded', 'waiting'];

    /**
     * Minutes between rings while an alert is unseen (0 = once).
     */
    public const REPEATS = [0, 2, 5];

    /**
     * Claim counts come from the reassignment pool (a large cached array), so each CRA's count is kept this long.
     */
    private const CLAIM_MINUTES = 30;

    /**
     * $user's sound settings, defaults filled in.
     *
     * @return array{sound: bool, kinds: array<string, bool>, volume: int, repeat: int, windows: bool, team: bool}
     */
    public static function settingsFor(User $user): array
    {
        $saved = (array) ($user->alert_settings ?? []);
        $kinds = [];
        foreach (self::KINDS as $kind) {
            $kinds[$kind] = (bool) ($saved['kinds'][$kind] ?? $kind !== 'claim');
        }

        return [
            'sound' => (bool) ($saved['sound'] ?? true),
            'kinds' => $kinds,
            'volume' => (int) ($saved['volume'] ?? 70),
            'repeat' => (int) ($saved['repeat'] ?? 5),
            'windows' => (bool) ($saved['windows'] ?? true),
            'team' => (bool) ($saved['team'] ?? false),
        ];
    }

    /**
     * What $user is waiting on now: per kind a count (0 = nothing), a title and up to three lines, and whether it is
     * their shift (no sound outside it). Supervisors with Team alerts on also get every CRA's customers wanting to order.
     *
     * @return array{inShift: bool, items: array<string, array{count: int, title: string, lines: list<string>, url: string}>}
     */
    public static function for(User $user): array
    {
        $settings = self::settingsFor($user);
        $now = CarbonImmutable::now(config('segmentation.timezone'));
        $shift = SmsAiSettings::shiftOf($user);
        $time = $now->format('H:i');

        $readyCount = SmsReply::wantsToReorder()->where('user_id', $user->id)->count();
        $answerCount = app(SmsConversations::class)->toAnswerCount($user->id);
        $phone = SmsTextsStrip::phone($user, $now->startOfDay());
        $reserved = app(SmsReservations::class)->dueSummary($user->id);
        $claim = $settings['kinds']['claim'] ? self::claimCount($user) : 0;

        $items = [
            'ready' => [
                'count' => $readyCount,
                'title' => $readyCount === 1 ? '1 customer wants to order' : "{$readyCount} customers want to order",
                'lines' => self::names(SmsReply::wantsToReorder()->where('user_id', $user->id)),
                'url' => route('sms-reminders.ready.index'),
            ],
            'answer' => [
                'count' => $answerCount,
                'title' => $answerCount === 1 ? '1 customer needs an answer' : "{$answerCount} customers need an answer",
                'lines' => self::names(SmsReply::needsAnswer()->where('user_id', $user->id)->where('kind', '!=', SmsReply::YES)),
                'url' => route('sms-reminders.conversations.index', ['filter' => 'needs']),
            ],
            'phone' => [
                'count' => $phone['state'] === 'failing' ? 1 : 0,
                'title' => 'Your phone stopped sending',
                'lines' => $phone['since'] ? ['Texts failing since '.$phone['since']->format('g:i A').' · check the phone'] : [],
                'url' => route('sms-reminders.index', ['status' => 'failed']),
            ],
            'reserved' => [
                'count' => $reserved['count'],
                'title' => $reserved['count'] === 1 ? '1 reserved order to process today' : "{$reserved['count']} reserved orders to process today",
                'lines' => $reserved['lines'],
                'url' => route('sms-reminders.ready.index'),
            ],
            'claim' => [
                'count' => $claim,
                'title' => $claim === 1 ? '1 of your customers is open for claim' : "{$claim} of your customers are open for claim",
                'lines' => $claim ? ['30 days with no reorder · see My dashboard'] : [],
                'url' => route('cra-dashboard'),
            ],
        ];

        $items = [...self::handOvers($user), ...$items];

        if ($settings['team'] && $user->can('sms_reminders.view_all')) {
            $team = SmsReply::wantsToReorder()->count();
            $items['team'] = [
                'count' => $team,
                'title' => $team === 1 ? 'Team: 1 customer wants to order' : "Team: {$team} customers want to order",
                'lines' => self::names(SmsReply::wantsToReorder()),
                'url' => route('sms-reminders.ready.index'),
            ];
        }

        // Overdue hand-overs ring for the supervisors picked whatever their own shift: the CRAs' shifts already timed them.
        $inShift = ($time >= $shift['from'] && $time < $shift['until']) || ($items['overdue']['count'] ?? 0) > 0;

        return ['inShift' => $inShift, 'items' => $items];
    }

    /**
     * The hand-over alerts (HandOverClock): her customers waiting ring_again_minutes or more of her shift, those a
     * supervisor reminded her of, and for the supervisors picked, every CRA's overdue customers.
     *
     * @return array<string, array{count: int, title: string, lines: list<string>, url: string}>
     */
    private static function handOvers(User $user): array
    {
        $clock = app(HandOverClock::class);
        $mine = $clock->waiting($user->id);
        $waiting = $mine->filter(fn (array $row) => $row['minutes'] >= HandOverClock::ringAgainMinutes())->values();
        $reminded = $mine->where('reminded', true)->values();
        $line = fn (array $row) => $row['name'].' · '.HandOverClock::label($row['minutes']);
        $url = fn (Collection $rows) => ($rows->first()['yes'] ?? true)
            ? route('sms-reminders.ready.index', ['phone' => $rows->first()['phone_key'] ?? null])
            : route('sms-reminders.conversations.index', ['phone' => $rows->first()['phone_key'], 'filter' => 'needs']);
        $supervisor = $reminded->isEmpty() ? null : SmsReply::whereIn('phone_key', $reminded->pluck('phone_key'))->whereNotNull('reminded_by')
            ->latest('reminded_at')->first()?->remindedBy?->displayName();

        $items = [
            'reminded' => [
                'count' => $reminded->count(),
                'title' => ($supervisor ?? 'Your supervisor').' is waiting on '.($reminded->count() === 1 ? $reminded->first()['name'] : $reminded->count().' customers'),
                'lines' => $reminded->take(3)->map($line)->all(),
                'url' => $reminded->isEmpty() ? route('sms-reminders.ready.index') : $url($reminded),
            ],
            'waiting' => [
                'count' => $waiting->count(),
                'title' => $waiting->count() === 1 ? $waiting->first()['name'].' is still waiting' : "{$waiting->count()} customers still waiting",
                'lines' => $waiting->take(3)->map($line)->all(),
                'url' => $waiting->isEmpty() ? route('sms-reminders.ready.index') : $url($waiting),
            ],
        ];

        if (HandOverClock::escalatesTo($user)) {
            $overdue = $clock->waiting()->filter(fn (array $row) => $row['minutes'] >= HandOverClock::teamMinutes())->values();
            $items = ['overdue' => [
                'count' => $overdue->count(),
                'title' => $overdue->count() === 1 ? 'Team: 1 customer waiting over 1 hour' : "Team: {$overdue->count()} customers waiting over 1 hour",
                'lines' => $overdue->take(3)->map(fn (array $row) => $row['name'].' · '.($row['cra']?->displayName() ?? 'No CRA').' · '.HandOverClock::label($row['minutes']))->all(),
                'url' => route('sms-reminders.ready.index', ['cra' => '']),
            ], ...$items];
        }

        return $items;
    }

    /**
     * The latest three customers' names among these replies.
     *
     * @param  Builder<SmsReply>  $replies
     * @return list<string>
     */
    private static function names(Builder $replies): array
    {
        return $replies->with('reminder:id,customer_name')->latest('received_at')->limit(10)->get(['id', 'phone_key', 'restock_reminder_id'])
            ->unique('phone_key')->take(3)
            ->map(fn (SmsReply $reply) => $reply->reminder?->customer_name ?: $reply->phone_key)->values()->all();
    }

    private static function claimCount(User $user): int
    {
        return (int) Cache::remember("cra-alerts:claim:{$user->id}", now()->addMinutes(self::CLAIM_MINUTES),
            fn () => app(CustomerReassignment::class)->atRiskFor($user)['open']);
    }
}
