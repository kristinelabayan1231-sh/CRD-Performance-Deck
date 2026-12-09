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
                'reply' => $forCra(SmsReply::needsAnswer())->distinct()->count('phone_key'),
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
        'yes' => ['Said yes · waiting for your call', 'bg-teal'],
        'ai' => ['AI assisted', 'bg-brand-500'],
        'stock' => ['Still has stock', 'bg-[#14b8a6]'],
        'not_interested' => ['Not interested', 'bg-[#8f8f8c]'],
        'answered' => ['Answered', 'bg-line'],
    ];

    /**
     * Each customer who replied in the last DAYS days (or still waits for an answer), in their group: said yes (Ready to
     * order), needs an answer (a reply no one answered yet, not a YES, the AI not on it, no order since), the AI in the middle of it,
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
        // An order made after their unanswered replies (in Pancake, without Mark reordered) answers them.
        $orderedAt = PancakeOrder::counted()->whereIn('phone_key', $waiting->keys())->selectRaw('phone_key, max(ordered_at) as at')
            ->groupBy('phone_key')->pluck('at', 'phone_key');
        $waiting = $waiting->reject(fn ($firstAt, $key) => isset($orderedAt[$key]) && (string) $orderedAt[$key] >= (string) $firstAt);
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
                    // Ready to order wins: an "ok"/"thanks" after a YES or the AI's confirmation keeps them there.
                    isset($yes[$key]) => 'yes',
                    isset($waiting[$key]) && ! isset($ai[$key]) => 'needs',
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
     * How many customers are in each group of the Replies list.
     *
     * @return array<string, int>
     */
    public function groupCounts(?int $craId): array
    {
        $groups = $this->groupsOf(fn (Builder $query, string $column = 'user_id') => $query->when($craId, fn (Builder $q) => $q->where($column, $craId)))->countBy('group');

        return collect(self::GROUPS)->map(fn ($group, string $key) => (int) ($groups[$key] ?? 0))->all();
    }

    /**
     * The threads for $craId (null = every CRA), latest activity first. $show: grouped (everyone who replied, in their
     * groups; $group narrows to one), reply (replies not answered yet), reorder (said YES, no call yet) or all.
     *
     * @return LengthAwarePaginator<int, array{phone_key: string, name: ?string, number: string, products: string, last_at: CarbonImmutable, last_text: string, kind: ?SmsReply, open: int, group: ?string, waiting_since: ?CarbonImmutable}>
     */
    public function threads(?int $craId, string $show, ?string $search, int $page, ?string $group = null): LengthAwarePaginator
    {
        $since = now()->subDays(self::DAYS);
        $forCra = fn (Builder $query, string $column = 'user_id') => $query->when($craId, fn (Builder $q) => $q->where($column, $craId));

        $replies = $forCra(SmsReply::whereNotNull('restock_reminder_id')->where('received_at', '>=', $since));
        // Unanswered replies stay listed however old, so the list always matches its count.
        $open = $forCra(SmsReply::needsAnswer());
        $grouped = $show === 'grouped' ? $this->groupsOf($forCra)->when($group, fn (Collection $rows) => $rows->where('group', $group)) : null;
        $last = match ($show) {
            'grouped' => $this->withLastActivity($grouped, $this->lastActivity($forCra, $replies)),
            'reply' => (clone $open)->selectRaw('phone_key, max(received_at) as last_at')->groupBy('phone_key')->pluck('last_at', 'phone_key'),
            'reorder' => $forCra(SmsReply::wantsToReorder())->selectRaw('phone_key, max(received_at) as last_at')->groupBy('phone_key')->pluck('last_at', 'phone_key'),
            'ai' => $forCra(self::aiHandling())->selectRaw('phone_key, max(updated_at) as last_at')->groupBy('phone_key')->pluck('last_at', 'phone_key'),
            'ready' => $this->readyToOrder($forCra),
            default => $this->lastActivity($forCra, $replies),
        };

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
        $aiStage = SmsAiFlow::whereIn('phone_key', $pageKeys)->where('updated_at', '>=', $since)->orderBy('id')->pluck('stage', 'phone_key');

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
        return SmsAiFlow::whereIn('stage', SmsAiFlow::OPEN)->where('updated_at', '>=', now()->subDays(SmsAiFlow::EXPIRES_DAYS));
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
     * their latest YES.
     *
     * @param  callable(Builder, string=): Builder  $forCra
     * @return Collection<string, string> phone key => latest YES
     */
    private function readyToOrder(callable $forCra): Collection
    {
        $yes = $forCra(SmsReply::wantsToReorder())->selectRaw('phone_key, max(received_at) as last_at')->groupBy('phone_key')->pluck('last_at', 'phone_key');
        $ordered = PancakeOrder::counted()->whereIn('phone_key', $yes->keys())->selectRaw('phone_key, max(ordered_on) as last_on')
            ->groupBy('phone_key')->pluck('last_on', 'phone_key');
        $tz = config('segmentation.timezone');

        return $yes->filter(fn ($at, $key) => ! isset($ordered[$key])
            || substr((string) $ordered[$key], 0, 10) < CarbonImmutable::parse($at)->timezone($tz)->toDateString());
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
        $since = now()->subDays(self::DAYS);
        $sent = $forCra(RestockReminder::where('status', RestockReminder::SENT)->where('sent_at', '>=', $since))
            ->selectRaw('phone_key, max(sent_at) as last_at')->groupBy('phone_key')->pluck('last_at', 'phone_key');
        $typed = $forCra(SmsMessage::join('restock_reminders', 'restock_reminders.id', '=', 'sms_messages.restock_reminder_id')
            ->where('sms_messages.sent_at', '>=', $since), 'sms_messages.phone_user_id')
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
                $items->push(['type' => 'event', 'body' => ($text->scheduler?->displayName() ?? 'A CRA').' scheduled a follow-up for '.$text->remind_on->format('M j').($text->note ? ' · note: '.$text->note : ''),
                    'at' => CarbonImmutable::parse($text->created_at), 'meta' => '']);
            } elseif ($text->isFollowUp() && $text->note) {
                // Added or moved by the customer's reply ("Said they still have stock").
                $items->push(['type' => 'event', 'body' => 'Follow-up '.$text->follow_up_number.' of '.RestockReminder::MAX_FOLLOW_UPS.' for '.$text->remind_on->format('M j').' · '.$text->note,
                    'at' => CarbonImmutable::parse($text->created_at), 'meta' => '']);
            } elseif ($text->isFollowUp()) {
                $items->push(['type' => 'event', 'body' => 'No reorder by 9 PM · follow-up '.$text->follow_up_number.' of '.RestockReminder::MAX_FOLLOW_UPS.' added for '.$text->remind_on->format('M j'),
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
            if ($reply->ai_category) {
                $items->push(['type' => 'event', 'ai' => true, 'body' => 'AI sorted: '.(SmsAiAgent::labels()[$reply->ai_category] ?? $reply->ai_category)
                    .($reply->ai_summary ? ' · '.$reply->ai_summary : ''), 'at' => CarbonImmutable::parse($reply->received_at)->addSeconds(2), 'meta' => '']);
            }
            // What the app read in it and did: "Read as Still has stock · Next follow-up moved to Dec 16".
            if ($reply->action) {
                $items->push(['type' => 'event', 'body' => 'Read as '.$reply->kindLabel().' · '.$reply->action,
                    'at' => CarbonImmutable::parse($reply->received_at)->addSecond(), 'meta' => '']);
            }
        });

        // Their Pancake orders since our first text, so the CRA sees one was made (e.g. straight in Pancake).
        $firstSent = $texts->whereNotNull('sent_at')->min('sent_at');
        $orders = $firstSent ? PancakeOrder::counted()->where('phone_key', $phoneKey)->where('ordered_at', '>=', $firstSent)->orderBy('ordered_at')
            ->get(['ordered_at', 'ordered_on', 'items', 'total_price', 'seller_name']) : collect();
        foreach ($orders as $order) {
            $what = collect($order->items ?? [])->map(fn (array $item) => ($item['qty'] ?? 1).'x '.($item['name'] ?? ''))->join(', ');
            $items->push(['type' => 'event', 'body' => 'Ordered in Pancake'.($what !== '' ? ' · '.$what : '').' · ₱'.number_format((float) $order->total_price)
                .($order->seller_name ? ' · by '.$order->seller_name : ''), 'at' => CarbonImmutable::parse($order->ordered_at), 'meta' => '']);
        }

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
            // Not once they have an order since that reply's day: Ready to order would leave them out anyway.
            'can_mark_ready' => $lastReply !== null && ! ($lastReply->kind === SmsReply::YES && $lastReply->handled_at === null)
                && ! $orders->contains(fn (PancakeOrder $order) => $order->ordered_on->toDateString() >= $lastReply->received_at->timezone($tz)->toDateString()),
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
            $steps[] = $step($followUp, $followUp->scheduled_by ? 'Follow-up (scheduled)' : $ordinal($followUp->follow_up_number).' follow-up');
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
