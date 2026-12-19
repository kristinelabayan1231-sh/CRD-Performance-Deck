<?php

namespace App\Support;

use App\Models\SmsAiFlow;
use App\Models\SmsAiFlowVersion;
use App\Models\User;
use App\Services\SmsAiAgent;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;

/**
 * The AI conversation flow supervisors edit (Settings → SMS Reminders → AI conversation flow): every text the AI sends,
 * the order confirmation's format, delivery days per area, the follow-ups to a customer quiet mid-order and where that
 * path ends, which kinds of reply the AI answers, how many order changes it takes, the 9 AM nudge and the conditions
 * on "Promos in effect?". Edits go to a draft; Publish makes it the next numbered version, which the AI uses from its
 * next reply. Anything never edited comes from config/sms_ai.php, so new settings in code reach old versions too. How
 * the AI reads a reply and the kinds of steps stay in code (SmsAiOrderFlow).
 */
class SmsAiFlowSettings
{
    /** Texts supervisors edit => label. */
    public const TEXTS = [
        'same_as_last' => 'Same as last order?',
        'which_promo' => 'Which promo? (a plain yes to 2+ promos)',
        'total_promo' => 'Total Bill when it’s a promo',
        'total_no_promo' => 'Total Bill when it isn’t a promo',
        'delivery_days' => 'Delivery days line',
        'confirmed' => 'Thank you',
        'hand_over' => 'Hand to the CRA (mid-order)',
        'hand_over_other' => 'Hand to the CRA (they asked for a call)',
        'ask_why' => 'Ask why',
        'thanks_reason' => 'Thanks for the reason',
        'later' => 'Later',
        'will_text' => 'They’ll text us',
        'already_ordered' => 'Says they ordered',
        'greeting' => 'Greeting (only “Hello”), with promos',
        'greeting_no_promo' => 'Greeting (only “Hello”), no promos',
        'stop_ask' => 'Ask why they stopped',
        'wrong_number' => 'Sorry text (wrong number)',
        'yes_nudge' => 'Nudge',
    ];

    /** Paths a customer can go quiet on mid-order => label. */
    public const QUIET_PATHS = [
        SmsAiFlow::OFFERED => 'After the promos',
        SmsAiFlow::ASKED_SAME => 'After “Same as last order?”',
        SmsAiFlow::CONFIRMING => 'After the Final order request',
    ];

    public const MAX_FOLLOW_UPS = 3;

    /** Kinds of reply supervisors switch on or off => [label, the AI's categories]. STOP, wrong number and questions always are. */
    public const REPLIES = [
        'ready_to_order' => ['Says yes', ['ready_to_order']],
        'picked' => ['Picks an order', ['picked', 'no_promo']],
        'confirmed' => ['Confirms (YES / OK)', ['confirmed']],
        'change' => ['Changes the order', ['change']],
        'not_interested' => ['No / not interested', ['not_interested', 'reason']],
        'later' => ['Later / has stock', ['later', 'has_stock', 'already_ordered']],
    ];

    /** Where a customer still quiet after the last follow-up goes => label. */
    public const QUIET_ENDS = [
        'ready' => 'Ready to order (CRA calls)',
        'cra' => 'The CRA (Needs an answer)',
        'follow_up' => 'Follow up again in N days',
    ];

    /** Conditions on "Promos in effect?" => [label, operators]. New kinds are added in code. */
    public const CONDITIONS = [
        'area' => ['Delivery area', ['is' => 'is', 'is_not' => 'is not']],
        'product' => ['Product of last order', ['is' => 'is', 'is_not' => 'is not']],
        'cra' => ['CRA', ['is' => 'is', 'is_not' => 'is not']],
        'time' => ['Time of day', ['before' => 'is before', 'after' => 'is from']],
    ];

    /** The area of every province in no other list. */
    public const REST_AREA = 'ncr_luzon';

    private const MEMO_SECONDS = 60;

    /** @var array{at: int, live: array<string, mixed>}|null */
    private static ?array $memo = null;

    private static bool $useDraft = false;

    /**
     * The flow as in config/sms_ai.php (never edited).
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        $areas = [];
        foreach ((array) config('sms_ai.delivery_days') as $key => $days) {
            if ($key === 'unknown') {
                continue;
            }
            $areas[] = ['key' => $key, 'label' => (string) config('sms_ai.area_labels.'.$key, Str::headline($key)), 'min' => (int) $days[0], 'max' => (int) $days[1],
                'provinces' => array_values((array) config('sms_ai.provinces.'.$key, []))];
        }
        $unknown = (array) config('sms_ai.delivery_days.unknown', [3, 5]);

        return [
            'texts' => collect((array) config('sms_ai.texts'))->only(array_keys(self::TEXTS))->map(fn ($text) => (string) $text)->all(),
            'confirmation' => (array) config('sms_ai.confirmation'),
            'areas' => $areas,
            'unknown_days' => [(int) $unknown[0], (int) $unknown[1]],
            'quiet' => [
                'first_after_minutes' => (int) config('sms_ai.quiet_follow_up_minutes'),
                'later_at' => (string) config('sms_ai.nudge_from'),
                'paths' => collect(self::QUIET_PATHS)->map(fn ($label, string $stage) => array_values((array) config('sms_ai.texts.quiet_follow_ups.'.$stage, [])))->all(),
                'end' => 'ready',
                'end_days' => 7,
                'end_note' => SmsAiAgent::WENT_QUIET,
            ],
            'replies' => array_fill_keys(array_keys(self::REPLIES), true),
            'changes' => (int) config('sms_ai.changes'),
            'follow_up_days' => ['no' => (int) config('sms_ai.follow_up_days.no'), 'later' => (int) config('sms_ai.follow_up_days.later')],
            'nudge' => ['on' => true, 'at' => (string) config('sms_ai.nudge_from')],
            'promo_rules' => ['match' => 'all', 'rules' => []],
        ];
    }

    /**
     * The published flow the AI uses (defaults when nothing was published), read at most once a minute per process.
     *
     * @return array<string, mixed>
     */
    public static function live(): array
    {
        if (self::$memo === null || self::$memo['at'] < time() - self::MEMO_SECONDS) {
            $saved = SmsAiFlowVersion::whereNotNull('number')->orderByDesc('number')->first()?->settings;
            self::$memo = ['at' => time(), 'live' => self::merge(self::defaults(), $saved ?? [])];
        }

        return self::$memo['live'];
    }

    /**
     * The flow being edited: the draft, else the live one.
     *
     * @return array<string, mixed>
     */
    public static function draft(): array
    {
        $saved = self::draftRow()?->settings;

        return $saved === null ? self::live() : self::merge(self::defaults(), $saved);
    }

    public static function hasDraft(): bool
    {
        return self::draftRow() !== null;
    }

    /**
     * The flow the AI uses now: the live one, or the draft while testing it (Simulation, useDraft).
     *
     * @return array<string, mixed>
     */
    public static function current(): array
    {
        return self::$useDraft ? self::draft() : self::live();
    }

    /** For this request only (Simulation): the AI follows the draft. */
    public static function useDraft(bool $on = true): void
    {
        self::$useDraft = $on;
    }

    public static function flush(): void
    {
        self::$memo = null;
        self::$useDraft = false;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public static function saveDraft(array $settings, ?User $by = null): void
    {
        $settings = self::merge(self::defaults(), $settings);
        $row = self::draftRow();
        if ($row) {
            $row->update(['settings' => $settings, 'user_id' => $by?->id]);
        } else {
            SmsAiFlowVersion::create(['number' => null, 'settings' => $settings, 'user_id' => $by?->id]);
        }
        self::$memo = null;
    }

    public static function discardDraft(): void
    {
        SmsAiFlowVersion::whereNull('number')->delete();
        self::$memo = null;
    }

    /**
     * The draft goes live as the next version.
     */
    public static function publish(?string $note, ?User $by = null): SmsAiFlowVersion
    {
        $version = SmsAiFlowVersion::create([
            'number' => (int) SmsAiFlowVersion::max('number') + 1,
            'settings' => self::draft(),
            'note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 250) : null,
            'user_id' => $by?->id,
            'published_at' => now(),
        ]);
        self::discardDraft();

        return $version;
    }

    /**
     * An old version back in the draft (publish it to go live).
     */
    public static function restore(SmsAiFlowVersion $version, ?User $by = null): void
    {
        self::saveDraft($version->settings, $by);
    }

    // What the AI reads.

    public static function text(string $key): string
    {
        if ($key === 'confirmation') {
            return self::confirmationTemplate(self::current()['confirmation']);
        }

        return (string) (self::current()['texts'][$key] ?? config('sms_ai.texts.'.$key, ''));
    }

    /**
     * The order confirmation with its {placeholders}: the title, the lines switched on ("Label: {key}", or a line's own
     * text), the Delivery Days line and the last line.
     *
     * @param  array<string, mixed>  $format
     */
    public static function confirmationTemplate(array $format): string
    {
        $lines = collect($format['lines'] ?? [])->filter(fn (array $line) => $line['on'] ?? true)
            ->map(fn (array $line) => trim((string) $line['label']).': '.(str_starts_with((string) $line['key'], 'custom') ? trim((string) ($line['text'] ?? '')) : '{'.$line['key'].'}'))
            ->join("\n");

        return collect([
            trim((string) ($format['title'] ?? '')),
            $lines,
            ($format['delivery_on'] ?? true) ? trim((string) ($format['delivery_label'] ?? 'Delivery Days')).': {delivery_days}' : '',
            trim((string) ($format['closing'] ?? '')),
        ])->filter(fn (string $part) => $part !== '')->join("\n\n");
    }

    /**
     * Delivery days [min, max] for a province (lowercase, spaces): its area's, the rest area's for one in no area, the
     * fallback's when there's none.
     *
     * @return array{0: int, 1: int}
     */
    public static function deliveryDaysFor(string $province, ?array $settings = null): array
    {
        $settings ??= self::current();
        if ($province === '') {
            return [(int) $settings['unknown_days'][0], (int) $settings['unknown_days'][1]];
        }

        $area = self::areaOf($province, $settings);

        return [(int) $area['min'], (int) $area['max']];
    }

    /**
     * The area of a province (lowercase, spaces), the rest area when it's in none.
     *
     * @return array{key: string, label: string, min: int, max: int, provinces: list<string>}
     */
    public static function areaOf(string $province, ?array $settings = null): array
    {
        $areas = collect(($settings ?? self::current())['areas']);

        return $areas->first(fn (array $area) => in_array($province, $area['provinces'] ?? [], true))
            ?? $areas->firstWhere('key', self::REST_AREA) ?? $areas->first();
    }

    /**
     * The follow-up texts to a customer quiet at this stage, in order (of $settings, else the flow in use).
     *
     * @param  array<string, mixed>|null  $settings
     * @return list<string>
     */
    public static function quietTexts(string $stage, ?array $settings = null): array
    {
        return array_values(array_filter((array) (($settings ?? self::current())['quiet']['paths'][$stage] ?? []), fn ($text) => is_string($text) && trim($text) !== ''));
    }

    /**
     * @return array{first_after_minutes: int, later_at: string, paths: array<string, list<string>>, end: string, end_days: int, end_note: string}
     */
    public static function quiet(): array
    {
        return self::current()['quiet'];
    }

    /** Whether the AI answers this category of reply on its own (the flow's switches; the website's in SmsAiSettings). */
    public static function answers(string $category): bool
    {
        foreach (self::REPLIES as $key => [, $categories]) {
            if (in_array($category, $categories, true)) {
                return (bool) (self::current()['replies'][$key] ?? true);
            }
        }

        return true;
    }

    public static function changesAllowed(): int
    {
        return (int) self::current()['changes'];
    }

    public static function followUpDays(string $kind): int
    {
        return (int) (self::current()['follow_up_days'][$kind] ?? 7);
    }

    /**
     * @return array{on: bool, at: string}
     */
    public static function nudge(): array
    {
        return self::current()['nudge'];
    }

    /**
     * The conditions on "Promos in effect?" besides having promos: true when there are none.
     *
     * @param  Closure(): string  $province  their province (lowercase, spaces), read only when a condition needs it
     */
    public static function promosAllowed(Closure $province, ?int $productId, ?int $craId, CarbonImmutable $now): bool
    {
        $rules = self::current()['promo_rules'];
        if (($rules['rules'] ?? []) === []) {
            return true;
        }

        $results = collect($rules['rules'])->map(function (array $rule) use ($province, $productId, $craId, $now) {
            $value = (string) $rule['value'];

            return match ($rule['field']) {
                'area' => (self::areaOf($province())['key'] === $value) === ($rule['op'] === 'is'),
                'product' => ((string) $productId === $value) === ($rule['op'] === 'is'),
                'cra' => ((string) $craId === $value) === ($rule['op'] === 'is'),
                'time' => $rule['op'] === 'before' ? $now->format('H:i') < $value : $now->format('H:i') >= $value,
                default => true,
            };
        });

        return ($rules['match'] ?? 'all') === 'any' ? $results->contains(true) : ! $results->contains(false);
    }

    /** A province as the lists hold it: lowercase, hyphens as spaces, no "Province of". */
    public static function normalizeProvince(string $province): string
    {
        $province = trim(preg_replace('/\s+/', ' ', str_replace(['-', '_'], ' ', mb_strtolower($province))));

        return (string) preg_replace('/^province of /', '', $province);
    }

    // The editor.

    /**
     * What changed from one flow to another, one line each.
     *
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     * @return list<string>
     */
    public static function changes(array $from, array $to): array
    {
        $lines = [];
        foreach (self::TEXTS as $key => $label) {
            if (($from['texts'][$key] ?? '') !== ($to['texts'][$key] ?? '')) {
                $lines[] = "{$label}: text changed";
            }
        }
        if (self::confirmationTemplate($from['confirmation']) !== self::confirmationTemplate($to['confirmation'])) {
            $lines[] = 'Final order request: format changed';
        }

        $fromAreas = collect($from['areas'])->keyBy('key');
        $toAreas = collect($to['areas'])->keyBy('key');
        foreach ($toAreas as $key => $area) {
            $old = $fromAreas->get($key);
            if (! $old) {
                $lines[] = "Delivery days: new area {$area['label']} ({$area['min']}–{$area['max']} days)";

                continue;
            }
            if ([$old['min'], $old['max']] !== [$area['min'], $area['max']]) {
                $lines[] = "Delivery days · {$area['label']}: {$old['min']}–{$old['max']} → {$area['min']}–{$area['max']}";
            }
            if ($old['label'] !== $area['label']) {
                $lines[] = "Delivery days: {$old['label']} renamed {$area['label']}";
            }
            $added = array_diff($area['provinces'], $old['provinces']);
            $removed = array_diff($old['provinces'], $area['provinces']);
            if ($added || $removed) {
                $lines[] = "Delivery days · {$area['label']}: ".collect([$added ? '+'.implode(', +', array_map(fn ($p) => Str::title($p), $added)) : null,
                    $removed ? '−'.implode(', −', array_map(fn ($p) => Str::title($p), $removed)) : null])->filter()->join(' ');
            }
        }
        foreach ($fromAreas->diffKeys($toAreas) as $area) {
            $lines[] = "Delivery days: area {$area['label']} removed";
        }
        if ($from['unknown_days'] !== $to['unknown_days']) {
            $lines[] = 'Delivery days · No province: '.implode('–', $from['unknown_days']).' → '.implode('–', $to['unknown_days']);
        }

        if ($from['quiet']['first_after_minutes'] !== $to['quiet']['first_after_minutes']) {
            $lines[] = 'Follow-up 1: after '.self::minutesLabel($from['quiet']['first_after_minutes']).' → '.self::minutesLabel($to['quiet']['first_after_minutes']);
        }
        if ($from['quiet']['later_at'] !== $to['quiet']['later_at']) {
            $lines[] = 'Later follow-ups: next day '.SmsAiSettings::timeLabel($from['quiet']['later_at']).' → '.SmsAiSettings::timeLabel($to['quiet']['later_at']);
        }
        foreach (self::QUIET_PATHS as $stage => $label) {
            $old = $from['quiet']['paths'][$stage] ?? [];
            $new = $to['quiet']['paths'][$stage] ?? [];
            if (count($old) !== count($new)) {
                $lines[] = "{$label}: ".count($old).' → '.count($new).' follow-ups';
            }
            foreach ($new as $index => $text) {
                if (isset($old[$index]) && $old[$index] !== $text) {
                    $lines[] = "{$label} · Follow-up ".($index + 1).': text changed';
                }
            }
        }
        if ([$from['quiet']['end'], $from['quiet']['end_days'], $from['quiet']['end_note']] !== [$to['quiet']['end'], $to['quiet']['end_days'], $to['quiet']['end_note']]) {
            $lines[] = 'Still quiet after the follow-ups: '.self::endLabel($from['quiet']).' → '.self::endLabel($to['quiet']);
        }

        foreach (self::REPLIES as $key => [$label]) {
            if (($from['replies'][$key] ?? true) !== ($to['replies'][$key] ?? true)) {
                $lines[] = "Customer replies · {$label}: ".(($to['replies'][$key] ?? true) ? 'AI answers' : 'waits for the CRA');
            }
        }
        if ($from['changes'] !== $to['changes']) {
            $lines[] = "Order changes the AI takes: {$from['changes']} → {$to['changes']}";
        }
        foreach (['no' => 'After a no', 'later' => 'After later'] as $kind => $label) {
            if ($from['follow_up_days'][$kind] !== $to['follow_up_days'][$kind]) {
                $lines[] = "{$label}: follow up in {$from['follow_up_days'][$kind]} → {$to['follow_up_days'][$kind]} days";
            }
        }
        if ($from['nudge'] !== $to['nudge']) {
            $lines[] = 'Nudge: '.($to['nudge']['on'] ? 'every day '.SmsAiSettings::timeLabel($to['nudge']['at']) : 'off');
        }
        if ($from['promo_rules'] !== $to['promo_rules']) {
            $lines[] = 'Promos in effect?: conditions changed';
        }

        return $lines;
    }

    /**
     * Checks before publishing: every text written and under 3 SMS, days that make sense.
     *
     * @param  array<string, mixed>  $settings
     * @return list<array{ok: bool, label: string}>
     */
    public static function checks(array $settings): array
    {
        $texts = collect($settings['texts'])->merge(collect($settings['quiet']['paths'])->flatten())->push(self::confirmationTemplate($settings['confirmation']));
        $empty = collect($settings['texts'])->filter(fn ($text) => trim((string) $text) === '')->keys()->map(fn ($key) => self::TEXTS[$key] ?? $key);
        $long = $texts->filter(fn ($text) => mb_strlen((string) $text) > 459)->count();
        $badDays = collect($settings['areas'])->push(['min' => $settings['unknown_days'][0], 'max' => $settings['unknown_days'][1]])
            ->contains(fn (array $area) => $area['min'] < 1 || $area['max'] < $area['min']);

        return [
            ['ok' => $empty->isEmpty(), 'label' => $empty->isEmpty() ? 'No step without a message' : 'Empty message: '.$empty->join(', ')],
            ['ok' => $long === 0, 'label' => $long === 0 ? 'Every text under 3 SMS' : "{$long} text(s) over 3 SMS"],
            ['ok' => ! $badDays, 'label' => $badDays ? 'Delivery days: a minimum above its maximum' : 'Delivery days in order'],
        ];
    }

    public static function minutesLabel(int $minutes): string
    {
        return $minutes % 60 === 0 ? ($minutes / 60).' '.Str::plural('hour', $minutes / 60) : "{$minutes} minutes";
    }

    /**
     * @param  array<string, mixed>  $quiet
     */
    public static function endLabel(array $quiet): string
    {
        return $quiet['end'] === 'follow_up' ? "Follow up again in {$quiet['end_days']} days" : (self::QUIET_ENDS[$quiet['end']] ?? $quiet['end']);
    }

    /**
     * Saved settings over the defaults: whole sections replace, keys added in code since come from the defaults.
     *
     * @param  array<string, mixed>  $defaults
     * @param  array<string, mixed>  $saved
     * @return array<string, mixed>
     */
    private static function merge(array $defaults, array $saved): array
    {
        $merged = array_replace($defaults, array_intersect_key($saved, $defaults));
        foreach (['texts', 'confirmation', 'quiet', 'replies', 'follow_up_days', 'nudge', 'promo_rules'] as $section) {
            $merged[$section] = array_replace($defaults[$section], is_array($saved[$section] ?? null) ? $saved[$section] : []);
        }
        $merged['quiet']['paths'] = array_replace($defaults['quiet']['paths'], is_array($saved['quiet']['paths'] ?? null) ? $saved['quiet']['paths'] : []);

        return $merged;
    }

    private static function draftRow(): ?SmsAiFlowVersion
    {
        return SmsAiFlowVersion::whereNull('number')->first();
    }
}
