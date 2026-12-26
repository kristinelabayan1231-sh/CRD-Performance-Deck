<?php

namespace App\Services;

use App\Models\DoNotText;
use App\Models\PancakeOrder;
use App\Models\RestockReminder;
use App\Models\SmsAiFlow;
use App\Models\SmsDeclineReason;
use App\Models\SmsMessage;
use App\Models\SmsReply;
use App\Models\SmsTemplate;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * SMS Reminders → Conversations: every customer texted or who replied in the last DAYS days, as chat threads. A
 * thread is one customer (main number): the restock texts and follow-ups sent, texts typed by the CRA and their
 * replies, in time order, with what happened in between (follow-up added, no response, reordered).
 */
class SmsConversations
{
    /** How far back the threads list goes (unanswered replies are listed however old). */
    public const DAYS = 30;

    public const PER_PAGE = 50;

    /** Phone keys per whereIn, so a long list never builds one huge query. */
    private const CHUNK = 1000;

    /**
     * What the Conversations page shows whichever list is open: the chat of $phone (when $user may open it) and the counts.
     *
     * @return array<string, mixed>
     */
    public function page(User $user, ?int $craId, ?string $phone, bool $all = false): array
    {
        $thread = $phone ? $this->thread($phone, $all) : null;
        if ($thread && $thread['latest']->user_id !== $user->id && ! $user->can('sms_reminders.view_all')) {
            $thread = null;
        }
        $forCra = fn (Builder $query) => $query->when($craId, fn (Builder $q) => $q->where('user_id', $craId));

        return [
            'thread' => $thread,
            'phone' => $thread ? $phone : null,
            'craId' => $craId,
            'cras' => LeadGenerator::cras(),
            'canDial' => (bool) $user->call_webhook_url,
            'optedOut' => $thread && DoNotText::has($phone),
            'templates' => $thread ? SmsTemplate::where('user_id', $thread['latest']->user_id)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'body']) : collect(),
            'counts' => [
                'reply' => $this->toAnswerCount($craId),
                'reorder' => $forCra(SmsReply::wantsToReorder())->distinct()->count('phone_key'),
                'ai' => $forCra(self::aiHandling())->distinct()->count('phone_key'),
                'ready' => $this->readyToOrder($forCra)->count(),
                'follow_ups' => $forCra(RestockReminder::followUpsToSend())->count(),
                'no_response' => $forCra(RestockReminder::noResponse())->count(),
            ],
        ];
    }

    /**
     * The groups of the Replies list (show=grouped), in the order they show: group => [label, dot classes]. A customer
     * is in one group only, the first that fits (groupsOf).
     */
    public const GROUPS = [
        'needs' => ['Needs an answer', 'bg-coral-700'],
        'ai' => ['AI assisted', 'bg-brand-500'],
        'stock' => ['Still has stock', 'bg-[#14b8a6]'],
        'not_interested' => ['Not interested', 'bg-[#8f8f8c]'],
        'answered' => ['Answered', 'bg-line'],
    ];

    /**
     * Each customer who replied in the last DAYS days (or still waits for an answer), in their group: needs an answer
     * (a reply no one answered yet, not a YES, the AI not on it), said yes (Ready to order: stillOpen leaves them out), the AI in the middle of it,
     * still has stock or later, not interested (or opted out, or not interested on the call after a YES), else
     * answered. Latest reply first, whatever the group, so a customer the CRA just answered stays at the top.
     *
     * @param  callable(Builder, string=): Builder  $forCra
     * @return Collection<string, array{group: string, at: string, waiting_since: ?string}> phone key => group, in list order
     */
    private function groupsOf(callable $forCra): Collection
    {
        $since = now()->subDays(self::DAYS);
        $waiting = $forCra(SmsReply::needsAnswer())->where('kind', '!=', SmsReply::YES)
            ->selectRaw('phone_key, min(received_at) as first_at')->groupBy('phone_key')->pluck('first_at', 'phone_key');
        $latest = $forCra(SmsReply::whereNotNull('restock_reminder_id')->where('received_at', '>=', $since))->orderBy('received_at')->orderBy('id')
            ->get(['phone_key', 'kind', 'received_at'])->keyBy('phone_key');
        $yes = $this->readyToOrder($forCra);
        $ai = $forCra(self::aiHandling())->pluck('phone_key')->flip();
        $notOnCall = $forCra(SmsDeclineReason::where('source', SmsDeclineReason::CALL)->where('created_at', '>=', $since))
            ->selectRaw('phone_key, max(created_at) as at')->groupBy('phone_key')->pluck('at', 'phone_key');

        return collect($latest->keys())->concat($waiting->keys())->concat($yes->keys())->map(fn ($key) => (string) $key)->unique()
            ->mapWithKeys(function (string $key) use ($waiting, $latest, $yes, $ai, $notOnCall) {
                $reply = $latest[$key] ?? null;
                $at = (string) ($reply?->received_at ?? $yes[$key] ?? $waiting[$key] ?? '');
                $group = match (true) {
                    isset($waiting[$key]) && ! isset($ai[$key]) => 'needs',
                    isset($yes[$key]) => 'yes',
                    isset($ai[$key]) => 'ai',
                    isset($notOnCall[$key]) && (string) $notOnCall[$key] >= (string) $reply?->received_at => 'not_interested',
                    in_array($reply?->kind, [SmsReply::HAS_STOCK, SmsReply::LATER], true) => 'stock',
                    in_array($reply?->kind, [SmsReply::NOT_INTERESTED, SmsReply::STOP, SmsReply::WRONG_NUMBER], true) => 'not_interested',
                    default => 'answered',
                };

                return [$key => ['group' => $group, 'at' => $at, 'waiting_since' => $group === 'needs' ? (string) $waiting[$key] : null]];
            })
            ->sort(fn (array $a, array $b) => strcmp($b['at'], $a['at']));
    }

    /**
     * The grouped customers (groupsOf) but those who reordered since their latest text, and those in Ready to order
     * (said YES, whether or not the AI is still taking their order): they wait there for the CRA's call.
     *
     * @param  callable(Builder, string=): Builder  $forCra
     * @return Collection<string, array{group: string, at: string, waiting_since: ?string}>
     */
    private function stillOpen(callable $forCra): Collection
    {
        $grouped = $this->groupsOf($forCra);

        return $grouped->except([...$this->reordered($grouped->keys())->keys()->all(), ...$this->inReadyToOrder($grouped->keys())]);
    }

    /**
     * Which of these customers are in Ready to order: they leave Conversations while they wait there.
     *
     * @param  iterable<string>  $phoneKeys  the customers to check
     * @return list<string> phone keys
     */
    public function inReadyToOrder(iterable $phoneKeys): array
    {
        $ready = [];
        foreach (collect($phoneKeys)->map(fn ($key) => (string) $key)->unique()->chunk(self::CHUNK) as $keys) {
            $keys = $keys->values()->all();
            $ready = [...$ready, ...$this->readyToOrder(fn (Builder $query) => $query->whereIn('phone_key', $keys))->keys()->map(fn ($key) => (string) $key)->all()];
        }

        return $ready;
    }

    /**
     * How many customers have a reply waiting for an answer, leaving out those in Ready to order: the Conversations
     * and Replies count.
     */
    public function toAnswerCount(?int $craId): int
    {
        $keys = SmsReply::needsAnswer()->when($craId, fn (Builder $query) => $query->where('user_id', $craId))->distinct()->pluck('phone_key');

        return $keys->count() - count($this->inReadyToOrder($keys));
    }

    /**
     * How many customers are in each group of the Replies list.
     *
     * @return array<string, int>
     */
    public function groupCounts(?int $craId, ?CarbonImmutable $day = null): array
    {
        $forCra = fn (Builder $query, string $column = 'user_id') => $query->when($craId, fn (Builder $q) => $q->where($column, $craId));
        $grouped = $this->stillOpen($forCra);
        $groups = ($day ? $this->onDay($grouped, $forCra, $day, carryOver: true) : $grouped)->countBy('group');

        return collect(self::GROUPS)->map(fn ($group, string $key) => (int) ($groups[$key] ?? 0))->all();
    }

    /**
     * Groups still waiting on the CRA: on today's list they stay listed from earlier days, so none get missed.
     */
    public const CARRIED_OVER = ['needs'];

    /**
     * The threads for $craId (null = every CRA), latest activity first. $show: grouped (everyone who replied, in their
     * groups; $group narrows to one), reply (replies not answered yet), reorder (said YES, no call yet) or all.
     * Grouped and all leave out customers who reordered since their latest text (reordered()), and with $day (a Manila
     * day) list only customers with a reply or a typed text that day (all: any text that day); today also keeps
     * CARRIED_OVER customers from earlier days.
     *
     * @return LengthAwarePaginator<int, array{phone_key: string, name: ?string, number: string, products: string, last_at: CarbonImmutable, last_text: string, kind: ?SmsReply, open: int, group: ?string, waiting_since: ?CarbonImmutable}>
     */
    public function threads(?int $craId, string $show, ?string $search, int $page, ?string $group = null, ?CarbonImmutable $day = null): LengthAwarePaginator
    {
        $since = now()->subDays(self::DAYS);
        $forCra = fn (Builder $query, string $column = 'user_id') => $query->when($craId, fn (Builder $q) => $q->where($column, $craId));

        $replies = $forCra(SmsReply::whereNotNull('restock_reminder_id')->where('received_at', '>=', $since));
        // Unanswered replies stay listed however old, so the list always matches its count.
        $open = $forCra(SmsReply::needsAnswer());
        $grouped = null;
        if ($show === 'grouped') {
            $grouped = $this->stillOpen($forCra);
            $grouped = ($day ? $this->onDay($grouped, $forCra, $day, carryOver: true) : $grouped)
                ->when($group, fn (Collection $rows) => $rows->where('group', $group));
        }
        $last = match ($show) {
            'grouped' => $day ? $grouped->map(fn (array $row) => $row['day_at']) : $this->withLastActivity($grouped, $this->lastActivity($forCra, $replies)),
            'reply' => (clone $open)->selectRaw('phone_key, max(received_at) as last_at')->groupBy('phone_key')->pluck('last_at', 'phone_key'),
            'reorder' => $forCra(SmsReply::wantsToReorder())->selectRaw('phone_key, max(received_at) as last_at')->groupBy('phone_key')->pluck('last_at', 'phone_key'),
            'ai' => $forCra(self::aiHandling())->selectRaw('phone_key, max(updated_at) as last_at')->groupBy('phone_key')->pluck('last_at', 'phone_key'),
            'ready' => $this->readyToOrder($forCra),
            default => $day ? $this->activityBetween($forCra, ...$this->dayBounds($day)) : $this->lastActivity($forCra, $replies),
        };
        if ($show === 'all') {
            $last = $last->except([...$this->reordered($last->keys())->keys()->all(), ...$this->inReadyToOrder($last->keys())]);
        }
        if ($show === 'reply') {
            $last = $last->except($this->inReadyToOrder($last->keys()));
        }

        if ($search !== null && trim($search) !== '') {
            $term = trim($search);
            $digits = preg_replace('/\D+/', '', $term);
            $matching = RestockReminder::whereIn('phone_key', $last->keys())
                ->where(fn (Builder $q) => $q->whereLike('customer_name', '%'.$term.'%')
                    ->when(strlen($digits) >= 4, fn (Builder $q) => $q->orWhere('phone_key', 'like', '%'.substr($digits, -10).'%')))
                ->distinct()->pluck('phone_key')->flip();
            $last = $last->filter(fn ($at, $key) => isset($matching[$key]));
        }

        // Latest activity first in every list, so a customer never drops down the list once the CRA answers them.
        $keys = $last->sortDesc()->keys()->map(fn ($key) => (string) $key);
        $pageKeys = $keys->forPage($page, self::PER_PAGE)->values()->all();
        $openCounts = (clone $open)->whereIn('phone_key', $pageKeys)->selectRaw('phone_key, count(*) as n')->groupBy('phone_key')->pluck('n', 'phone_key');
        $latestReminder = RestockReminder::whereIn('phone_key', $pageKeys)->orderByDesc('remind_on')->get(['phone_key', 'customer_name', 'phone_number', 'products', 'user_id'])->unique('phone_key')->keyBy('phone_key');
        $latestReply = SmsReply::whereIn('phone_key', $pageKeys)->latest('received_at')->get(['phone_key', 'body', 'kind', 'follow_up_on', 'received_at'])->unique('phone_key')->keyBy('phone_key');
        $latestSent = RestockReminder::whereIn('phone_key', $pageKeys)->where('status', RestockReminder::SENT)->latest('sent_at')->get(['phone_key', 'message', 'sent_at'])->unique('phone_key')->keyBy('phone_key');
        $aiStage = SmsAiFlow::answered()->whereIn('phone_key', $pageKeys)->where('updated_at', '>=', $since)->orderBy('id')->pluck('stage', 'phone_key');

        $rows = collect($pageKeys)->map(function (string $key) use ($last, $openCounts, $latestReminder, $latestReply, $latestSent, $aiStage, $grouped) {
            $reply = $latestReply[$key] ?? null;
            $sent = $latestSent[$key] ?? null;
            $lastText = $reply && (! $sent || $reply->received_at->gte($sent->sent_at)) ? $reply->body : (string) $sent?->message;

            return [
                'phone_key' => $key,
                'name' => $latestReminder[$key]?->customer_name,
                'number' => (string) $latestReminder[$key]?->phone_number,
                'products' => (string) $latestReminder[$key]?->products,
                'user_id' => $latestReminder[$key]?->user_id,
                'last_at' => CarbonImmutable::parse($last[$key]),
                'last_text' => $lastText,
                'kind' => $reply,
                'open' => (int) ($openCounts[$key] ?? 0),
                'ai' => self::AI_BADGES[$aiStage[$key] ?? ''] ?? null,
                'group' => $grouped[$key]['group'] ?? null,
                'waiting_since' => ($grouped[$key]['waiting_since'] ?? null) ? CarbonImmutable::parse($grouped[$key]['waiting_since'], 'UTC') : null,
            ];
        });

        return new LengthAwarePaginator($rows, $keys->count(), self::PER_PAGE, $page, ['path' => request()->url(), 'query' => request()->query()]);
    }

    /** The AI follow-up agent's stage with a customer => [badge, classes] in the Conversations list. */
    public const AI_BADGES = [
        SmsAiFlow::OFFERED => ['AI taking the order', 'bg-brand-500 text-ink'],
        SmsAiFlow::ASKED_SAME => ['AI taking the order', 'bg-brand-500 text-ink'],
        SmsAiFlow::CONFIRMING => ['AI taking the order', 'bg-brand-500 text-ink'],
        SmsAiFlow::CONFIRMED => ['Confirmed by customer', 'bg-teal/15 text-teal-700'],
        SmsAiFlow::HANDED_OVER => ['Handed over by AI', 'bg-[#fff1e6] text-[#9a3d06]'],
        SmsAiFlow::REASON_ASKED => ['AI asked why', 'bg-canvas text-muted'],
    ];

    /**
     * Customers the AI follow-up agent is in the middle of (taking an order, asked why, asked what they meant).
     */
    private static function aiHandling(): Builder
    {
        return SmsAiFlow::answered()->whereIn('stage', SmsAiFlow::OPEN)->where('updated_at', '>=', now()->subDays(SmsAiFlow::EXPIRES_DAYS));
    }

    /**
     * Opted out: customers who get no texts, because they replied STOP (or HINTO, AYAW…) or their CRA marked them
     * "Asked not to be texted". Newest first; $how narrows to 'stop' or 'asked'. A customer belongs to the CRA of their
     * latest text; numbers with no text show only when every CRA is shown.
     *
     * @return LengthAwarePaginator<int, array{phone_key: string, name: ?string, number: string, products: string, how: string, reason: string, at: CarbonImmutable, last_texted: ?CarbonImmutable}>
     */
    public function optedOut(?int $craId, ?string $how, ?string $search, int $page): LengthAwarePaginator
    {
        $rows = $this->optedOutRows($craId)
            ->when($how, fn (Collection $rows) => $rows->where('how', $how));

        if ($search !== null && trim($search) !== '') {
            $term = mb_strtolower(trim($search));
            $digits = substr((string) preg_replace('/\D+/', '', $term), -10);
            $rows = $rows->filter(fn (array $row) => str_contains(mb_strtolower((string) $row['name']), $term)
                || (strlen($digits) >= 4 && str_contains($row['phone_key'], $digits)));
        }

        $pageRows = $rows->values()->forPage($page, self::PER_PAGE)->values();
        $lastTexted = RestockReminder::whereIn('phone_key', $pageRows->pluck('phone_key'))->where('status', RestockReminder::SENT)
            ->selectRaw('phone_key, max(sent_at) as last_at')->groupBy('phone_key')->pluck('last_at', 'phone_key');
        $pageRows = $pageRows->map(fn (array $row) => [...$row,
            'last_texted' => isset($lastTexted[$row['phone_key']]) ? CarbonImmutable::parse($lastTexted[$row['phone_key']], 'UTC') : null]);

        return new LengthAwarePaginator($pageRows, $rows->count(), self::PER_PAGE, $page, ['path' => request()->url(), 'query' => request()->query()]);
    }

    /**
     * How many customers opted out for $craId (null = every CRA): all, replied STOP, asked their CRA.
     *
     * @return array{all: int, stop: int, asked: int}
     */
    public function optedOutCounts(?int $craId): array
    {
        $rows = $this->optedOutRows($craId);

        return ['all' => $rows->count(), 'stop' => $rows->where('how', 'stop')->count(), 'asked' => $rows->where('how', 'asked')->count()];
    }

    /**
     * Every opted-out number of $craId, newest first, with the customer from their latest text.
     *
     * @return Collection<int, array{phone_key: string, name: ?string, number: string, products: string, how: string, reason: string, at: CarbonImmutable}>
     */
    private function optedOutRows(?int $craId): Collection
    {
        $optedOut = DoNotText::orderByDesc('created_at')->orderByDesc('id')->get(['phone_key', 'reason', 'created_at']);
        $latest = RestockReminder::whereIn('phone_key', $optedOut->pluck('phone_key'))->orderByDesc('remind_on')->orderByDesc('id')
            ->get(['phone_key', 'customer_name', 'phone_number', 'products', 'user_id'])->unique('phone_key')->keyBy('phone_key');

        return $optedOut
            ->filter(fn (DoNotText $row) => $craId === null || $latest->get($row->phone_key)?->user_id === $craId)
            ->map(function (DoNotText $row) use ($latest) {
                $text = $latest->get($row->phone_key);

                return [
                    'phone_key' => $row->phone_key,
                    'name' => $text?->customer_name,
                    'number' => (string) ($text?->phone_number ?? $row->phone_key),
                    'products' => (string) $text?->products,
                    'how' => str_starts_with($row->reason, 'Replied') ? 'stop' : 'asked',
                    'reason' => $row->reason,
                    'at' => CarbonImmutable::parse($row->created_at),
                ];
            })
            ->values();
    }

    /**
     * How many customers are ready to order for $craId (null = every CRA): the Ready to order tab's count.
     */
    public function readyCount(?int $craId): int
    {
        return $this->readyToOrder(fn (Builder $query) => $query->when($craId, fn (Builder $q) => $q->where('user_id', $craId)))->count();
    }

    /**
     * Ready to order: customers who replied YES, not answered yet, with no Pancake order (not canceled) since the day of
     * their latest YES, and reserved customers who haven't ordered since (SmsReservations::open()).
     *
     * @param  callable(Builder, string=): Builder  $forCra
     * @return Collection<string, string> phone key => latest YES (or when reserved, the later of the two)
     */
    private function readyToOrder(callable $forCra): Collection
    {
        $yes = $forCra(SmsReply::wantsToReorder())->selectRaw('phone_key, max(received_at) as last_at')->groupBy('phone_key')->pluck('last_at', 'phone_key');
        $ordered = PancakeOrder::counted()->whereIn('phone_key', $yes->keys())->selectRaw('phone_key, max(ordered_on) as last_on')
            ->groupBy('phone_key')->pluck('last_on', 'phone_key');
        $tz = config('segmentation.timezone');

        $ready = $yes->filter(fn ($at, $key) => ! isset($ordered[$key])
            || substr((string) $ordered[$key], 0, 10) < CarbonImmutable::parse($at)->timezone($tz)->toDateString());

        foreach (app(SmsReservations::class)->open($forCra) as $key => $reservation) {
            $ready[(string) $key] = max((string) ($ready[$key] ?? ''), $reservation->created_at->utc()->toDateTimeString());
        }

        return $ready;
    }

    /**
     * Each grouped customer's latest time: their latest reply, or a later text sent or typed to them.
     *
     * @param  Collection<string, array{group: string, at: string, waiting_since: ?string}>  $grouped
     * @param  Collection<string, string>  $activity
     * @return Collection<string, string> phone key => latest time
     */
    private function withLastActivity(Collection $grouped, Collection $activity): Collection
    {
        return $grouped->map(fn (array $row, string $key) => max($row['at'], (string) ($activity[$key] ?? '')));
    }

    /**
     * Each customer's latest text sent, typed or received.
     *
     * @param  callable(Builder, string=): Builder  $forCra
     * @return Collection<string, string> phone key => latest time
     */
    private function lastActivity(callable $forCra, Builder $replies): Collection
    {
        return $this->activityBetween($forCra, now()->subDays(self::DAYS), null, $replies);
    }

    /**
     * Each customer's latest text sent, typed or received from $from (to $to). Without $replies, replies to our texts.
     * With $withSent false, only replies and texts the CRA typed (the automatic texts left out).
     *
     * @param  callable(Builder, string=): Builder  $forCra
     * @return Collection<string, string> phone key => latest time
     */
    private function activityBetween(callable $forCra, CarbonInterface $from, ?CarbonInterface $to, ?Builder $replies = null, bool $withSent = true): Collection
    {
        $since = $from;
        $replies ??= $forCra(SmsReply::whereNotNull('restock_reminder_id')->where('received_at', '>=', $since)
            ->when($to, fn (Builder $q) => $q->where('received_at', '<=', $to)));
        $sent = ! $withSent ? collect() : $forCra(RestockReminder::where('status', RestockReminder::SENT)->where('sent_at', '>=', $since)
            ->when($to, fn (Builder $q) => $q->where('sent_at', '<=', $to)))
            ->selectRaw('phone_key, max(sent_at) as last_at')->groupBy('phone_key')->pluck('last_at', 'phone_key');
        $typed = $forCra(SmsMessage::join('restock_reminders', 'restock_reminders.id', '=', 'sms_messages.restock_reminder_id')
            ->where('sms_messages.sent_at', '>=', $since)->when($to, fn (Builder $q) => $q->where('sms_messages.sent_at', '<=', $to)), 'sms_messages.phone_user_id')
            ->selectRaw('restock_reminders.phone_key, max(sms_messages.sent_at) as last_at')->groupBy('restock_reminders.phone_key')->pluck('last_at', 'phone_key');
        $received = (clone $replies)->selectRaw('phone_key, max(received_at) as last_at')->groupBy('phone_key')->pluck('last_at', 'phone_key');

        $last = collect();
        foreach ([$sent, $typed, $received] as $times) {
            foreach ($times as $key => $at) {
                $last[(string) $key] = max($last[(string) $key] ?? '', (string) $at);
            }
        }

        return $last;
    }

    /**
     * The start and end of $day (a Manila day), in UTC as the texts are saved.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function dayBounds(CarbonImmutable $day): array
    {
        $start = CarbonImmutable::parse($day->toDateString(), config('segmentation.timezone'));

        return [$start->utc(), $start->endOfDay()->utc()];
    }

    /**
     * The grouped customers with a reply, or a text the CRA typed, on $day; each with day_at, their latest that day.
     * With $carryOver, today also keeps CARRIED_OVER customers from earlier days, at their latest time.
     *
     * @param  Collection<string, array{group: string, at: string, waiting_since: ?string}>  $grouped
     * @param  callable(Builder, string=): Builder  $forCra
     * @return Collection<string, array{group: string, at: string, waiting_since: ?string, day_at: string}>
     */
    private function onDay(Collection $grouped, callable $forCra, CarbonImmutable $day, bool $carryOver = false): Collection
    {
        [$from, $to] = $this->dayBounds($day);
        $onDay = $this->activityBetween($forCra, $from, $to, withSent: false);
        $isToday = $day->toDateString() === CarbonImmutable::now(config('segmentation.timezone'))->toDateString();

        return $grouped
            ->filter(fn (array $row, string $key) => isset($onDay[$key]) || ($carryOver && $isToday && in_array($row['group'], self::CARRIED_OVER, true)))
            ->map(fn (array $row, string $key) => [...$row, 'day_at' => (string) ($onDay[$key] ?? $row['at'])])
            ->sort(fn (array $a, array $b) => strcmp($b['day_at'], $a['day_at']));
    }

    /**
     * How many customers who replied in the last DAYS days left the list because they reordered on $day (a Manila day).
     */
    public function reorderedOn(?int $craId, CarbonImmutable $day): int
    {
        [$from, $to] = $this->dayBounds($day);
        $replied = SmsReply::whereNotNull('restock_reminder_id')->where('received_at', '>=', now()->subDays(self::DAYS))
            ->when($craId, fn (Builder $q) => $q->where('user_id', $craId))->distinct()->pluck('phone_key');

        return $this->reordered($replied)->filter(fn (string $at) => $at >= $from->toDateTimeString() && $at <= $to->toDateTimeString())->count();
    }

    /**
     * Customers who reordered since the latest text sent to them (or in the last DAYS days, before any was sent): marked
     * reordered (Mark reordered, Create order) or a Pancake order (not canceled or deleted). They are in Orders
     * Confirmed now, and come back with their next restock text; a reply still to answer after the reorder keeps them.
     *
     * @param  iterable<string>  $phoneKeys  the customers to check
     * @return Collection<string, string> phone key => when they reordered (UTC)
     */
    public function reordered(iterable $phoneKeys): Collection
    {
        $since = now()->subDays(self::DAYS)->utc()->toDateTimeString();
        $marked = collect();
        $ordered = collect();
        foreach (collect($phoneKeys)->map(fn ($key) => (string) $key)->unique()->chunk(self::CHUNK) as $keys) {
            $keys = $keys->values()->all();
            $marked = $marked->union(RestockReminder::whereIn('phone_key', $keys)->where('reordered_at', '>=', $since)
                ->selectRaw('phone_key, max(reordered_at) as at')->groupBy('phone_key')->pluck('at', 'phone_key'));
            $ordered = $ordered->union(PancakeOrder::counted()->whereIn('phone_key', $keys)->where('ordered_at', '>=', $since)
                ->selectRaw('phone_key, max(ordered_at) as at')->groupBy('phone_key')->pluck('at', 'phone_key'));
        }

        $reorderedAt = collect();
        foreach ([$marked, $ordered] as $times) {
            foreach ($times as $key => $at) {
                $reorderedAt[(string) $key] = max($reorderedAt[(string) $key] ?? '', (string) $at);
            }
        }
        if ($reorderedAt->isEmpty()) {
            return $reorderedAt;
        }

        $lastSent = collect();
        $openAfter = collect();
        foreach ($reorderedAt->keys()->chunk(self::CHUNK) as $keys) {
            $keys = $keys->values()->all();
            $lastSent = $lastSent->union(RestockReminder::where('status', RestockReminder::SENT)->whereIn('phone_key', $keys)
                ->selectRaw('phone_key, max(sent_at) as at')->groupBy('phone_key')->pluck('at', 'phone_key'));
            $openAfter = $openAfter->union(SmsReply::needsAnswer()->whereIn('phone_key', $keys)
                ->selectRaw('phone_key, max(received_at) as at')->groupBy('phone_key')->pluck('at', 'phone_key'));
        }

        return $reorderedAt->filter(fn (string $at, string $key) => $at >= (string) ($lastSent[$key] ?? $since)
            && (! isset($openAfter[$key]) || (string) $openAfter[$key] <= $at));
    }

    /**
     * One customer's thread, oldest first: texts sent (restock and follow-ups), typed by the CRA, their replies, and
     * events. Only its latest day unless $all (earlier counts what's hidden). Null when the customer has no texts.
     *
     * @return array{latest: RestockReminder, items: list<array{type: string, body: string, at: CarbonImmutable, meta: string}>, earlier: int, can_mark_ready: bool, next: ?RestockReminder, steps: list<array{id: ?int, label: string, day: string, state: string, reason: ?string, reason_from: ?string}>}|null
     */
    public function thread(string $phoneKey, bool $all = false): ?array
    {
        $texts = RestockReminder::with(['scheduler', 'cra'])->where('phone_key', $phoneKey)->orderBy('remind_on')->orderBy('id')->get();

        if ($texts->isEmpty()) {
            return null;
        }

        $tz = config('segmentation.timezone');
        $items = collect();
        foreach ($texts as $text) {
            if ($text->status === RestockReminder::SENT && $text->sent_at) {
                [$label] = $text->why();
                $items->push(['type' => 'out', 'body' => (string) $text->message, 'at' => CarbonImmutable::parse($text->sent_at),
                    'meta' => $label.($text->covers && count($text->covers) > 1 ? ' for '.count($text->covers).' products' : '').' · '.$text->sent_at->timezone($tz)->format('g:i A').' · Sent']);
            }
            if ($text->isFollowUp() && $text->scheduled_by) {
                $items->push(['type' => 'event', 'body' => $text->isReserveText()
                    ? 'Reserved for '.$text->remind_on->format('D, M j').' by '.($text->scheduler?->displayName() ?? 'a CRA').' · follow-ups wait · the reserve text goes out that day'
                    : ($text->scheduler?->displayName() ?? 'A CRA').' scheduled a follow-up for '.$text->remind_on->format('M j').($text->note ? ' · note: '.$text->note : ''),
                    'at' => CarbonImmutable::parse($text->created_at), 'meta' => '']);
            } elseif ($text->isFollowUp() && $text->note) {
                // Added or moved by the customer's reply ("Said they still have stock").
                $items->push(['type' => 'event', 'body' => 'Follow-up '.$text->follow_up_number.' of '.RestockReminder::MAX_FOLLOW_UPS.' for '.$text->remind_on->format('M j').' · '.$text->note,
                    'at' => CarbonImmutable::parse($text->created_at), 'meta' => '']);
            } elseif ($text->isFollowUp()) {
                $items->push(['type' => 'event', 'body' => 'No reorder by 10 PM · follow-up '.$text->follow_up_number.' of '.RestockReminder::MAX_FOLLOW_UPS.' added for '.$text->remind_on->format('M j'),
                    'at' => CarbonImmutable::parse($text->created_at), 'meta' => '']);
            }
            if ($text->no_response_at) {
                $items->push(['type' => 'event', 'body' => 'No reorder after '.RestockReminder::MAX_FOLLOW_UPS.' follow-ups · moved to No response', 'at' => CarbonImmutable::parse($text->no_response_at), 'meta' => '']);
            }
            if ($text->reordered_at) {
                $items->push(['type' => 'event', 'body' => 'Marked reordered · follow-ups stopped', 'at' => CarbonImmutable::parse($text->reordered_at), 'meta' => '']);
            }
        }

        SmsMessage::with('sender')->whereIn('restock_reminder_id', $texts->modelKeys())->get()
            ->each(fn (SmsMessage $message) => $items->push(['type' => 'out', 'body' => $message->body, 'at' => CarbonImmutable::parse($message->sent_at),
                'ai' => $message->is_ai,
                'meta' => ($message->is_ai ? 'AI agent' : 'Typed by '.($message->sender?->displayName() ?? 'a CRA')).' · '.$message->sent_at->timezone($tz)->format('g:i A')]));
        $replies = SmsReply::where('phone_key', $phoneKey)->orderBy('received_at')->get();
        $replies->each(function (SmsReply $reply) use ($items, $tz) {
            $items->push(['type' => 'in', 'body' => $reply->body, 'at' => CarbonImmutable::parse($reply->received_at),
                'meta' => $reply->received_at->timezone($tz)->format('g:i A')]);
            // What the AI made of it (SmsAiAgent): "AI sorted: Ready to order · 2 box CanPro".
            if ($reply->ai_category && $reply->ai_category !== 'acknowledged') {
                $items->push(['type' => 'event', 'ai' => true, 'body' => 'AI sorted: '.(SmsAiAgent::labels()[$reply->ai_category] ?? $reply->ai_category)
                    .($reply->ai_summary ? ' · '.$reply->ai_summary : ''), 'at' => CarbonImmutable::parse($reply->received_at)->addSeconds(2), 'meta' => '']);
            }
            // Their survey answers so far (SmsSurveys): "Survey: Rating 2/5 · used 1–2 weeks".
            if (! $reply->ai_category && str_starts_with((string) $reply->ai_summary, 'Survey: ')) {
                $items->push(['type' => 'event', 'ai' => true, 'body' => $reply->ai_summary, 'at' => CarbonImmutable::parse($reply->received_at)->addSeconds(2), 'meta' => '']);
            }
            // What the app read in it and did: "Read as Still has stock · Next follow-up moved to Dec 16".
            if ($reply->action) {
                $items->push(['type' => 'event', 'body' => 'Read as '.$reply->kindLabel().' · '.$reply->action,
                    'at' => CarbonImmutable::parse($reply->received_at)->addSecond(), 'meta' => '']);
            }
        });

        $items = $items->sortBy(fn (array $item) => $item['at']->getTimestamp())->values();
        // The latest day only, unless asked: earlier days are a click away.
        $from = $items->isEmpty() ? null : $items->last()['at']->timezone($tz)->startOfDay();
        $shown = $all || ! $from ? $items : $items->filter(fn (array $item) => $item['at']->gte($from))->values();

        // Mark ready to order: their latest reply isn't an open YES yet.
        $lastReply = $replies->whereNotNull('restock_reminder_id')->last();

        return [
            'latest' => $texts->sortByDesc(fn (RestockReminder $text) => [$text->remind_on->toDateString(), $text->id])->first(),
            'items' => $shown->all(),
            'earlier' => $items->count() - $shown->count(),
            'can_mark_ready' => $lastReply !== null && ! ($lastReply->kind === SmsReply::YES && $lastReply->handled_at === null),
            'steps' => $this->steps($texts, $replies),
            'next' => $texts->first(fn (RestockReminder $text) => $text->isFollowUp() && in_array($text->status, [RestockReminder::PENDING, RestockReminder::QUEUED], true)),
        ];
    }

    /**
     * The customer's latest reminder and its follow-ups: "Reminder: Nov 24 · Sent", "1st follow-up: Dec 1 · Will be
     * texted", and the next automatic one's day while they haven't reordered ("2nd follow-up: Dec 8 · If no reorder").
     * Each sent one has its no-reorder reason: the CRA's (no_reorder_reason), else the customer's first reply to it.
     *
     * @param  Collection<int, RestockReminder>  $texts  oldest first
     * @param  Collection<int, SmsReply>  $replies  oldest first
     * @return list<array{id: ?int, label: string, day: string, state: string, reason: ?string, reason_from: ?string}>
     */
    private function steps(Collection $texts, Collection $replies): array
    {
        $reminder = $texts->filter(fn (RestockReminder $text) => ! $text->isFollowUp() && in_array($text->status, RestockReminder::COVERING, true))->last();
        if (! $reminder) {
            return [];
        }

        $ordinal = fn (int $n) => $n.match ($n) {
            1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th'
        };
        $dayOf = fn (RestockReminder $text) => ($text->sent_at ? CarbonImmutable::parse($text->sent_at)->timezone(config('segmentation.timezone')) : $text->remind_on)->format('M j');
        $stateOf = fn (RestockReminder $text) => $text->status === RestockReminder::SKIPPED ? ($text->error ?: 'Skipped') : $text->statusLabel();

        $followUps = $texts->filter(fn (RestockReminder $text) => $text->isFollowUp() && $text->remind_on->gt($reminder->remind_on))->values();
        $chain = collect([$reminder])->concat($followUps)->values();
        $sentTimes = $chain->filter(fn (RestockReminder $text) => $text->sent_at)->map(fn (RestockReminder $text) => $text->sent_at)->values();
        $step = function (RestockReminder $text, string $label) use ($dayOf, $stateOf, $replies, $sentTimes): array {
            $reply = null;
            if ($text->sent_at && ! $text->no_reorder_reason) {
                $next = $sentTimes->first(fn ($at) => $at->gt($text->sent_at));
                $reply = $replies->first(fn (SmsReply $reply) => $reply->received_at->gte($text->sent_at) && (! $next || $reply->received_at->lt($next)));
            }

            return ['id' => $text->id, 'label' => $label, 'day' => $dayOf($text), 'state' => $stateOf($text),
                'reason' => $text->no_reorder_reason ?? $reply?->body, 'reason_from' => $text->no_reorder_reason ? 'CRA' : ($reply ? 'Customer' : null)];
        };

        $steps = [$step($reminder, 'Reminder')];
        foreach ($followUps as $followUp) {
            $steps[] = $step($followUp, $followUp->isReserveText() ? 'Reserve text' : ($followUp->scheduled_by ? 'Follow-up (scheduled)' : $ordinal($followUp->follow_up_number).' follow-up'));
        }

        // The next automatic follow-up, not added yet: 7 days after the last text sent, if they still haven't reordered.
        $lastSent = $texts->filter(fn (RestockReminder $text) => $text->status === RestockReminder::SENT && $text->remind_on->gte($reminder->remind_on))->last();
        $waiting = $followUps->contains(fn (RestockReminder $text) => in_array($text->status, [RestockReminder::PENDING, RestockReminder::QUEUED], true));
        $stopped = $texts->contains(fn (RestockReminder $text) => $text->reordered_at || $text->no_response_at)
            || ($lastSent && $replies->contains(fn (SmsReply $reply) => in_array($reply->kind, SmsReply::STOPS_FOLLOW_UPS, true) && $reply->received_at->gte($lastSent->sent_at)));
        if ($lastSent && ! $waiting && ! $stopped && $lastSent->follow_up_number < $lastSent->maxFollowUpsOn(CarbonImmutable::parse($lastSent->sent_at)->timezone(config('segmentation.timezone'))->startOfDay())) {
            $steps[] = ['id' => null, 'label' => $ordinal($lastSent->follow_up_number + 1).' follow-up', 'day' => CarbonImmutable::parse($lastSent->sent_at)->timezone(config('segmentation.timezone'))->addDays(RestockReminder::followUpGap($lastSent->follow_up_number + 1))->format('M j'), 'state' => 'If no reorder', 'reason' => null, 'reason_from' => null];
        }

        return $steps;
    }
}
