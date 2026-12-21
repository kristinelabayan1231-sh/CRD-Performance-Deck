<?php

namespace App\Services;

use App\Models\CallRecording;
use App\Models\PancakeOrder;
use App\Models\RestockReminder;
use App\Models\SmsAiCall;
use App\Models\SmsMessage;
use App\Models\SmsReply;
use App\Models\User;
use App\Support\SmsAiSettings;
use App\Support\SmsHoldout;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Exclusive Lead Tracker → AI Performance: what the restock texts, follow-ups, typed texts and the AI agent did for each
 * CRA and each day of a range. Texts sent = restock texts + follow-ups (sent) + texts typed by the CRA + the AI's answers.
 * Replies count customers (one per kind). Orders from texts are the Orders Confirmed orders (SmsOrdersFromTexts), canceled
 * ones counted but out of the sales. AI cost = the CRA's non-simulated Claude calls. Not catered = replies that came in
 * outside the AI's hours (her shift when the AI is off for her) and still wait for an answer, plus follow-ups due on an earlier day that never went out.
 * The CVR check sets each CRA's CVR Tracker orders against the orders from texts: those not on the tracker are the gap.
 */
class SmsAiPerformance
{
    /** Most rows listed under Not catered yet. */
    private const PENDING_ROWS = 50;

    public function __construct(private SmsOrdersFromTexts $fromTexts, private CvrTracker $cvr) {}

    /**
     * @param  Collection<int, User>  $cras  the CRAs shown
     * @return array{cras: Collection<int, array<string, mixed>>, totals: array<string, mixed>, days: Collection<int, array<string, mixed>>, replies: Collection<int, array{kind: string, label: string, classes: string, customers: int}>, pending: Collection<int, array<string, mixed>>, pendingCount: int, products: Collection<int, array<string, mixed>>, cvr: Collection<int, array<string, mixed>>}
     */
    public function report(Collection $cras, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $tz = config('segmentation.timezone');
        $ids = $cras->pluck('id')->all();
        $fromUtc = $from->timezone($tz)->startOfDay()->utc();
        $toUtc = $to->timezone($tz)->endOfDay()->utc();
        $now = CarbonImmutable::now($tz);
        $day = fn ($at) => CarbonImmutable::parse($at, 'UTC')->timezone($tz)->toDateString();

        $texts = RestockReminder::where('status', RestockReminder::SENT)->whereIn('user_id', $ids)->whereBetween('sent_at', [$fromUtc, $toUtc])
            ->toBase()->get(['user_id', 'phone_key', 'kind', 'sent_at'])
            ->map(fn ($text) => ['cra' => (int) $text->user_id, 'phone' => (string) $text->phone_key, 'what' => $text->kind === RestockReminder::FOLLOW_UP ? 'follow_up' : 'restock', 'day' => $day($text->sent_at)]);
        $typed = SmsMessage::whereIn('phone_user_id', $ids)->whereBetween('sent_at', [$fromUtc, $toUtc])
            ->toBase()->get(['phone_user_id', 'phone_number', 'is_ai', 'sent_at'])
            ->map(fn ($message) => ['cra' => (int) $message->phone_user_id, 'phone' => LeadGenerator::normalizePhone((string) $message->phone_number), 'what' => $message->is_ai ? 'ai' : 'typed', 'day' => $day($message->sent_at)]);
        $sent = $texts->concat($typed);

        $replies = SmsReply::whereIn('user_id', $ids)->whereNotNull('restock_reminder_id')->whereBetween('received_at', [$fromUtc, $toUtc])
            ->toBase()->get(['user_id', 'phone_key', 'kind', 'received_at', 'handled_at'])
            ->map(fn ($reply) => ['cra' => (int) $reply->user_id, 'phone' => (string) $reply->phone_key, 'kind' => (string) $reply->kind,
                'at' => CarbonImmutable::parse($reply->received_at, 'UTC')->timezone($tz), 'open' => $reply->handled_at === null]);

        $calls = SmsAiCall::whereIn('user_id', $ids)->where('simulated', false)->whereBetween('created_at', [$fromUtc, $toUtc])
            ->toBase()->get(['user_id', 'cost_usd', 'created_at'])
            ->map(fn ($call) => ['cra' => (int) $call->user_id, 'cost' => (float) $call->cost_usd, 'day' => $day($call->created_at)]);

        $orders = $this->fromTexts->between(count($ids) === 1 ? $ids[0] : null, $from, $to, withProducts: true)
            ->whereIn('cra_id', $ids)->values();
        $live = $orders->where('canceled', false);

        $byId = $cras->keyBy('id');
        $afterShift = fn (array $reply) => self::outsideShift($byId[$reply['cra']] ?? null, $reply['at']);
        $pending = $this->pending($cras, $now);

        $craRows = $cras->map(function (User $cra) use ($sent, $replies, $calls, $orders, $live, $pending) {
            $mine = fn (Collection $rows) => $rows->where('cra', $cra->id);

            return ['user' => $cra, ...$this->figures($mine($sent), $mine($replies), $mine($calls), $orders->where('cra_id', $cra->id), $live->where('cra_id', $cra->id)),
                'notCatered' => $pending->where('cra_id', $cra->id)->count()];
        })->filter(fn (array $row) => $row['texts'] + $row['replied'] + $row['orders'] + $row['calls'] + $row['notCatered'] > 0 || $row['user']->sms_ai_enabled)->values();

        $days = collect();
        for ($date = $from->startOfDay(); $date->lte($to); $date = $date->addDay()) {
            $key = $date->toDateString();
            $dayReplies = $replies->filter(fn (array $reply) => $reply['at']->toDateString() === $key);
            $late = $dayReplies->filter($afterShift);
            $missed = $pending->where('kind', 'follow_up')->where('due', $key)->count();
            $days->push(['date' => $date, ...$this->figures($sent->where('day', $key), $dayReplies, $calls->where('day', $key),
                $orders->filter(fn (array $row) => $row['ordered_at']->toDateString() === $key), $live->filter(fn (array $row) => $row['ordered_at']->toDateString() === $key)),
                'late' => $late->count() + $missed, 'lateOpen' => $late->where('open', true)->count() + $missed]);
        }

        $kinds = $replies->groupBy('kind')->map(fn (Collection $rows) => $rows->pluck('phone')->unique()->count());
        $replyRows = collect(SmsReply::KINDS)->map(fn (array $kind, string $key) => ['kind' => $key, 'label' => $kind[0], 'classes' => $kind[1], 'customers' => (int) ($kinds[$key] ?? 0)])
            ->filter(fn (array $row) => $row['customers'] > 0)->sortByDesc('customers')->values();

        return [
            'cras' => $craRows,
            'totals' => [...$this->figures($sent, $replies, $calls, $orders, $live), 'aiOn' => $cras->where('sms_ai_enabled', true)->count(), 'craCount' => $cras->count()],
            'days' => $days,
            'replies' => $replyRows,
            'pending' => $pending->take(self::PENDING_ROWS)->values(),
            'pendingCount' => $pending->count(),
            'products' => $this->products($live),
            'cvr' => $this->cvrCheck($cras, $live, $from, $to),
            'holdout' => $this->holdout($cras, $from, $to),
            'handOvers' => $this->handOvers($cras, $fromUtc, $toUtc, $now),
        ];
    }

    /**
     * How fast CRAs answered the customers waiting on them (HandOverClock): every YES and every reply the AI handed to
     * her (or couldn't read), one per customer a day. Answered = her first call of 10 s or more, typed text, Mark
     * answered or order after it; the wait is in minutes of her shift. Never answered = nothing a day later. Yes → order
     * = a YES customer with an order within SmsOrdersFromTexts::DAYS days.
     *
     * @param  Collection<int, User>  $cras
     * @return array{total: int, withinHour: int, avgMinutes: ?int, never: int, yes: int, yesOrdered: int}
     */
    private function handOvers(Collection $cras, CarbonImmutable $fromUtc, CarbonImmutable $toUtc, CarbonImmutable $now): array
    {
        $byId = $cras->keyBy('id');
        $replies = SmsReply::whereIn('user_id', $byId->keys()->all())->whereNotNull('restock_reminder_id')->whereBetween('received_at', [$fromUtc, $toUtc])
            ->where(fn ($query) => $query->where('kind', SmsReply::YES)
                ->orWhere(fn ($q) => $q->where('kind', SmsReply::OTHER)->where(fn ($c) => $c->whereNull('ai_category')->orWhereIn('ai_category', ['needs_cra', 'complaint', 'unclear']))))
            ->orderBy('received_at')->toBase()->get(['user_id', 'phone_key', 'kind', 'received_at', 'handled_at', 'handled_by'])
            ->unique(fn ($reply) => $reply->phone_key.'|'.CarbonImmutable::parse($reply->received_at, 'UTC')->timezone(config('segmentation.timezone'))->toDateString())
            ->values();
        $phones = $replies->pluck('phone_key')->unique()->values()->all();

        // When something was done for each customer: typed texts, calls of 10 s+, orders (any time after the range starts).
        $done = [];
        $add = function ($phone, $at) use (&$done) {
            $done[(string) $phone][] = CarbonImmutable::parse($at, 'UTC');
        };
        $orders = [];
        foreach (array_chunk($phones, 1000) as $chunk) {
            SmsMessage::join('restock_reminders', 'restock_reminders.id', '=', 'sms_messages.restock_reminder_id')
                ->whereIn('restock_reminders.phone_key', $chunk)->whereNotNull('sms_messages.sent_by')->where('sms_messages.is_ai', false)
                ->where('sms_messages.sent_at', '>=', $fromUtc)->toBase()->get(['restock_reminders.phone_key', 'sms_messages.sent_at'])
                ->each(fn ($row) => $add($row->phone_key, $row->sent_at));
            CallRecording::whereIn('phone_key', $chunk)->where('duration_seconds', '>=', 10)->where('called_at', '>=', $fromUtc)
                ->toBase()->get(['phone_key', 'called_at'])->each(fn ($row) => $add($row->phone_key, $row->called_at));
            PancakeOrder::counted()->whereIn('phone_key', $chunk)->where('ordered_at', '>=', $fromUtc)->toBase()->get(['phone_key', 'ordered_at'])
                ->each(function ($row) use ($add, &$orders) {
                    $add($row->phone_key, $row->ordered_at);
                    $orders[(string) $row->phone_key][] = CarbonImmutable::parse($row->ordered_at, 'UTC');
                });
        }

        $rows = $replies->map(function ($reply) use ($byId, $done, $orders, $now) {
            $at = CarbonImmutable::parse($reply->received_at, 'UTC');
            $acts = collect($done[(string) $reply->phone_key] ?? [])->filter(fn (CarbonImmutable $time) => $time->gt($at));
            if ($reply->handled_at && $reply->handled_by) {
                $acts->push(CarbonImmutable::parse($reply->handled_at, 'UTC'));
            }
            $first = $acts->min();
            $cra = $byId[(int) $reply->user_id];

            return [
                'minutes' => $first ? HandOverClock::shiftMinutes($cra, $at, $first) : null,
                'never' => $first === null && $at->lt($now->subDay()),
                'yes' => $reply->kind === SmsReply::YES,
                'ordered' => collect($orders[(string) $reply->phone_key] ?? [])->contains(fn (CarbonImmutable $time) => $time->gt($at) && $time->lte($at->addDays(SmsOrdersFromTexts::DAYS))),
            ];
        });
        $answered = $rows->whereNotNull('minutes');

        return [
            'total' => $rows->count(),
            'withinHour' => $answered->filter(fn (array $row) => $row['minutes'] <= HandOverClock::teamMinutes())->count(),
            'avgMinutes' => $answered->isEmpty() ? null : (int) round($answered->avg('minutes')),
            'never' => $rows->where('never', true)->count(),
            'yes' => $rows->where('yes', true)->count(),
            'yesOrdered' => $rows->where('yes', true)->where('ordered', true)->count(),
        ];
    }

    /**
     * Texted vs held back (SmsHoldout): of the customers whose list text was due in the range, how many of each ordered
     * within SmsOrdersFromTexts::DAYS days (any Pancake order, canceled and deleted left out). Only customers whose days
     * are over count; the rest are still counting. The difference is what the texts bring in. Null when nobody was held
     * back in the range.
     *
     * @param  Collection<int, User>  $cras
     * @return array{texted: array{customers: int, ordered: int, rate: float}, held: array{customers: int, ordered: int, rate: float}, lift: float, counting: int, percent: int, from: string, until: string}|null
     */
    private function holdout(Collection $cras, CarbonImmutable $from, CarbonImmutable $to): ?array
    {
        $tz = config('segmentation.timezone');
        $days = SmsOrdersFromTexts::DAYS;
        $settledBy = CarbonImmutable::now($tz)->subDays($days)->toDateString();
        $lists = RestockReminder::where('kind', RestockReminder::REMINDER)->whereIn('user_id', $cras->pluck('id')->all())
            ->whereBetween('remind_on', [$from->toDateString(), $to->toDateString()])
            ->where(fn ($query) => $query->where('status', RestockReminder::SENT)->orWhere(fn ($q) => $q->where('status', RestockReminder::SKIPPED)->where('error', SmsHoldout::REASON)))
            ->orderBy('remind_on')->toBase()->get(['phone_key', 'status', 'remind_on', 'sent_at'])
            ->map(fn ($text) => ['phone' => (string) $text->phone_key, 'held' => $text->status === RestockReminder::SKIPPED,
                'day' => $text->sent_at ? CarbonImmutable::parse($text->sent_at, 'UTC')->timezone($tz)->toDateString() : substr((string) $text->remind_on, 0, 10)])
            ->unique('phone')->values();

        if ($lists->where('held', true)->isEmpty()) {
            return null;
        }

        $settled = $lists->filter(fn (array $row) => $row['day'] <= $settledBy);
        $orderDays = [];
        foreach ($settled->pluck('phone')->chunk(1000) as $chunk) {
            PancakeOrder::counted()->whereIn('phone_key', $chunk->all())->where('ordered_on', '>=', $from->toDateString())
                ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', PancakeOrder::CANCELED))
                ->toBase()->get(['phone_key', 'ordered_on'])
                ->each(function ($order) use (&$orderDays) {
                    $orderDays[(string) $order->phone_key][] = substr((string) $order->ordered_on, 0, 10);
                });
        }
        $ordered = fn (array $row) => collect($orderDays[$row['phone']] ?? [])
            ->contains(fn (string $on) => $on >= $row['day'] && $on <= CarbonImmutable::parse($row['day'])->addDays($days)->toDateString());
        $side = function (Collection $rows) use ($ordered) {
            $count = $rows->filter($ordered)->count();

            return ['customers' => $rows->count(), 'ordered' => $count, 'rate' => $rows->isEmpty() ? 0.0 : round(100 * $count / $rows->count(), 2)];
        };
        $texted = $side($settled->where('held', false));
        $held = $side($settled->where('held', true));

        return ['texted' => $texted, 'held' => $held, 'lift' => round($texted['rate'] - $held['rate'], 2), 'counting' => $lists->count() - $settled->count(),
            'percent' => (int) config('sms_reminders.holdout.percent'), 'from' => (string) config('sms_reminders.holdout.from'), 'until' => (string) config('sms_reminders.holdout.until')];
    }

    /**
     * The figures of one CRA, one day or everyone, from the rows report() read.
     *
     * @return array{texts: int, restock: int, followUps: int, typed: int, ai: int, texted: int, replied: int, yes: int, later: int, stop: int, calls: int, cost: float, orders: int, sales: float}
     */
    private function figures(Collection $sent, Collection $replies, Collection $calls, Collection $orders, Collection $live): array
    {
        $customers = fn (string $kind) => $replies->where('kind', $kind)->pluck('phone')->unique()->count();

        return [
            'texts' => $sent->count(),
            'restock' => $sent->where('what', 'restock')->count(),
            'followUps' => $sent->where('what', 'follow_up')->count(),
            'typed' => $sent->where('what', 'typed')->count(),
            'ai' => $sent->where('what', 'ai')->count(),
            'texted' => $sent->pluck('phone')->unique()->count(),
            'replied' => $replies->pluck('phone')->unique()->count(),
            'yes' => $customers(SmsReply::YES),
            'later' => $customers(SmsReply::LATER),
            'stop' => $customers(SmsReply::STOP),
            'calls' => $calls->count(),
            'cost' => round((float) $calls->sum('cost'), 4),
            'orders' => $orders->count(),
            'sales' => (float) $live->sum('amount'),
        ];
    }

    /**
     * Not catered yet: replies still waiting for an answer that came in outside their CRA's shift, and follow-ups due on
     * an earlier day (or today, once the shift is over) that haven't gone out. Oldest first.
     *
     * @param  Collection<int, User>  $cras
     * @return Collection<int, array{kind: string, cra_id: int, cra: string, name: string, phone: string, what: string, why: string, at: CarbonImmutable, due: ?string, next: string}>
     */
    private function pending(Collection $cras, CarbonImmutable $now): Collection
    {
        $tz = config('segmentation.timezone');
        $byId = $cras->keyBy('id');

        $replies = SmsReply::needsAnswer()->whereIn('user_id', $byId->keys()->all())->orderBy('received_at')
            ->with('reminder:id,customer_name')->get(['id', 'user_id', 'restock_reminder_id', 'phone_key', 'phone_number', 'body', 'received_at'])
            ->filter(fn (SmsReply $reply) => self::outsideShift($byId[$reply->user_id], CarbonImmutable::parse($reply->received_at)->timezone($tz)))
            ->map(function (SmsReply $reply) use ($byId, $tz) {
                $cra = $byId[$reply->user_id];
                $at = CarbonImmutable::parse($reply->received_at)->timezone($tz);

                return ['kind' => 'reply', 'cra_id' => $cra->id, 'cra' => $cra->displayName(), 'name' => (string) $reply->reminder?->customer_name, 'phone' => (string) $reply->phone_number,
                    'what' => '"'.str((string) $reply->body)->limit(60).'" · '.$at->format('M j, g:i A'),
                    'why' => self::shiftLabel($cra), 'at' => $at, 'due' => null, 'next' => self::nextShift($cra, $at)];
            });

        $today = $now->toDateString();
        $followUps = RestockReminder::followUpsToSend()->whereIn('user_id', $byId->keys()->all())->whereDate('remind_on', '<=', $today)->orderBy('remind_on')
            ->get(['id', 'user_id', 'phone_number', 'customer_name', 'remind_on', 'follow_up_number'])
            ->filter(fn (RestockReminder $text) => $text->remind_on->toDateString() < $today || self::shiftOver($byId[$text->user_id], $now))
            ->map(function (RestockReminder $text) use ($byId, $tz) {
                $cra = $byId[$text->user_id];
                $due = CarbonImmutable::parse($text->remind_on->toDateString(), $tz);

                return ['kind' => 'follow_up', 'cra_id' => $cra->id, 'cra' => $cra->displayName(), 'name' => (string) $text->customer_name, 'phone' => (string) $text->phone_number,
                    'what' => 'Follow-up '.max(1, (int) $text->follow_up_number).' due '.$due->format('M j').', not sent', 'why' => 'Still waiting in the queue',
                    'at' => $due, 'due' => $due->toDateString(), 'next' => self::nextShift($cra, $due->endOfDay(), 'sent first')];
            });

        return $replies->concat($followUps)->sortBy(fn (array $row) => $row['at']->getTimestamp())->values();
    }

    /**
     * The products of the orders from texts: customers, quantity, sales, and how many of those customers came AI-assisted
     * or by a YES reply. Best seller (most customers) first.
     *
     * @param  Collection<int, array<string, mixed>>  $live
     * @return Collection<int, array{name: string, customers: int, qty: int, sales: float, ai: int, yes: int, share: int}>
     */
    private function products(Collection $live): Collection
    {
        $orderCount = max(1, $live->count());

        return $live->flatMap(fn (array $row) => $row['products']->map(fn (array $item) => [...$item, 'phone' => $row['phone_key'], 'source' => $row['source']]))
            ->groupBy('name')
            ->map(fn (Collection $items, string $name) => [
                'name' => $name,
                'customers' => $customers = $items->pluck('phone')->unique()->count(),
                'qty' => (int) $items->sum('qty'),
                'sales' => (float) $items->sum('sales'),
                'ai' => $items->where('source', 'ai')->pluck('phone')->unique()->count(),
                'yes' => $items->where('source', 'reply')->pluck('phone')->unique()->count(),
                'share' => (int) round($customers / $orderCount * 100),
            ])->sortByDesc('customers')->values();
    }

    /**
     * Each CRA's CVR Tracker orders against her orders from texts (not canceled): straight in Pancake = the tracker's
     * orders that didn't come from a text; an order from a text that isn't on the tracker is the gap, listed.
     *
     * @param  Collection<int, User>  $cras
     * @param  Collection<int, array<string, mixed>>  $live
     * @return Collection<int, array{user: User, pancake: int, texts: int, total: int, tracker: int, off: int, missing: Collection<int, array<string, mixed>>}>
     */
    private function cvrCheck(Collection $cras, Collection $live, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return $cras->map(function (User $cra) use ($live, $from, $to) {
            $tracker = $this->cvr->orderIdsBetween($cra, $from, $to)->flip();
            $texts = $live->where('cra_id', $cra->id);
            $onTracker = $texts->filter(fn (array $row) => isset($tracker[$row['order_id']]));
            $pancake = $tracker->count() - $onTracker->count();

            return ['user' => $cra, 'pancake' => $pancake, 'texts' => $texts->count(), 'total' => $pancake + $texts->count(), 'tracker' => $tracker->count(),
                'off' => $texts->count() - $onTracker->count(), 'missing' => $texts->reject(fn (array $row) => isset($tracker[$row['order_id']]))->values()];
        })->filter(fn (array $row) => $row['total'] + $row['tracker'] > 0)->values();
    }

    /**
     * The hours a CRA's replies are answered in: the AI agent's (6 AM–10 PM) while it's on for her, else her shift; null
     * when she has neither (no "outside").
     *
     * @return array{from: string, until: string}|null
     */
    private static function windowOf(?User $cra): ?array
    {
        if ($cra?->sms_ai_enabled) {
            return SmsAiSettings::hours();
        }

        return $cra?->shift_start && $cra->shift_end ? ['from' => $cra->shift_start, 'until' => $cra->shift_end] : null;
    }

    /**
     * Whether $at (Manila) falls outside the hours the CRA's replies are answered in (windowOf).
     */
    public static function outsideShift(?User $cra, CarbonImmutable $at): bool
    {
        $window = self::windowOf($cra);
        if (! $window) {
            return false;
        }
        $time = $at->format('H:i');

        return $time < $window['from'] || $time >= $window['until'];
    }

    private static function shiftOver(User $cra, CarbonImmutable $now): bool
    {
        $window = self::windowOf($cra);

        return ! $window || $now->format('H:i') >= $window['until'];
    }

    /**
     * "After the AI's hours (6:00 AM – 10:00 PM)" or "After the shift (1:00 PM – 10:00 PM)".
     */
    private static function shiftLabel(User $cra): string
    {
        $window = self::windowOf($cra);
        $time = fn (string $at) => CarbonImmutable::createFromFormat('H:i', $at)->format('g:i A');

        return ($cra->sms_ai_enabled ? "After the AI's hours" : 'After the shift').' ('.$time($window['from']).' – '.$time($window['until']).')';
    }

    /**
     * When it gets answered or sent, and by whom: "Now · AI" while its hours are on, else when they next start
     * ("Dec 8, 6:00 AM · AI").
     */
    private static function nextShift(User $cra, CarbonImmutable $at, ?string $who = null): string
    {
        $who ??= $cra->sms_ai_enabled ? 'AI' : 'CRA';
        $now = CarbonImmutable::now($at->timezone);
        $window = self::windowOf($cra);
        if (! $window) {
            return 'Next shift · '.$who;
        }
        if (! self::outsideShift($cra, $now)) {
            return 'Now · '.$who;
        }
        [$hour, $minute] = array_map('intval', explode(':', $window['from']));
        $start = $now->setTime($hour, $minute);

        return ($start->lte($now) ? $start->addDay() : $start)->format('M j, g:i A').' · '.$who;
    }
}
