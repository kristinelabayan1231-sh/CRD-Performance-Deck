<?php

namespace App\Services;

use App\Models\PancakeInboxChat;
use App\Models\PancakeOrder;
use App\Models\PancakePage;
use App\Models\PancakeReadyOrder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Pancake Chats → Inbox. The list is read from pancake_inbox_chats, so it opens at once; sync() brings it up to date
 * with the conversations changed in Pancake since the last sync, on every active page, and keeps only customers with a
 * phone number in the chat and a delivered order (so FSD's new leads stay out). It runs only while someone has the
 * inbox open (the page asks every 30 seconds): no scheduled job, and one sync at a time for everyone (a shared lock,
 * skipped when another finished in the last FRESH_SECONDS). Messages are never stored: a chat's latest 30 are read
 * from Pancake when it is opened and kept CHAT_SECONDS.
 */
class PancakeInbox
{
    /** A page's first sync looks back this far (its newest MAX_FIRST conversations): Pancake slows down on wider windows. */
    public const FIRST_HOURS = 24;

    /** Pages read for the first time in one sync; the rest follow in the next syncs, so each sync stays short. */
    public const FIRST_PAGES_PER_SYNC = 12;

    /** The newest conversations a page's first sync keeps. */
    public const MAX_FIRST = 200;

    /** The most changed conversations a page's later sync reads. */
    public const MAX_CHANGED = 600;

    /** A sync this soon after the last one is skipped: everyone shares it. */
    public const FRESH_SECONDS = 25;

    /** Each sync starts this much before the last one ended, so a conversation changed meanwhile isn't missed. */
    public const OVERLAP_SECONDS = 60;

    /** Chats listed at once, newest first. */
    public const LIST_LIMIT = 100;

    /** Seconds a chat's messages are kept before Pancake is read again. */
    public const CHAT_SECONDS = 20;

    private const SINCE_KEY = 'pancake-inbox.since';

    private const FAILED_KEY = 'pancake-inbox.failed';

    private const SYNCED_KEY = 'pancake-inbox.synced-at';

    public function __construct(private PancakeClient $pancake) {}

    /**
     * Bring the list up to date with Pancake, unless a sync ran in the last FRESH_SECONDS or one is running.
     *
     * @return array{ran: bool, saved: int}
     */
    public function sync(): array
    {
        if (! Cache::add('pancake-inbox.fresh', true, self::FRESH_SECONDS)) {
            return ['ran' => false, 'saved' => 0];
        }

        $lock = Cache::lock('pancake-inbox.sync', 120);
        if (! $lock->get()) {
            return ['ran' => false, 'saved' => 0];
        }

        try {
            return ['ran' => true, 'saved' => $this->pull()];
        } finally {
            $lock->release();
        }
    }

    /**
     * The chats the inbox lists: unread first, then newest first.
     *
     * @param  array{tab?: ?string, page?: ?string, q?: ?string, unread?: ?bool, customer?: ?bool}  $filters
     * @return Collection<int, PancakeInboxChat>
     */
    public function rows(array $filters): Collection
    {
        // The AI tab fills once the AI agent answers Pancake chats.
        if (($filters['tab'] ?? 'all') === 'ai') {
            return collect();
        }

        return $this->query($filters)
            // Ready to Order: chats marked ready and still waiting there.
            ->when(($filters['tab'] ?? 'all') === 'ready', fn ($query) => $query->whereIn('id', PancakeReadyOrder::open()->select('pancake_inbox_chat_id')))
            ->when($filters['unread'] ?? false, fn ($query) => $query->where('seen', false))
            // Customer wrote last: leaves out chats whose last message is the page's own (broadcasts, auto replies).
            ->when($filters['customer'] ?? false, fn ($query) => $query->where('last_from_customer', true))
            // Unread first, as Pancake does, then newest first.
            ->orderBy('seen')->orderByDesc('last_message_at')->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get();
    }

    /**
     * Unread chats (not yet opened in Pancake) for the page and search picked.
     *
     * @param  array{page?: ?string, q?: ?string}  $filters
     */
    public function unreadCount(array $filters): int
    {
        return $this->query($filters)->where('seen', false)->count();
    }

    /**
     * A chat's latest messages from Pancake, oldest first; with $loaded the ones before those.
     *
     * @return list<array{id: string, text: string, at: ?string, from_page: bool, by: ?string, attachments: list<array{type: string, url: ?string}>}>
     */
    public function messages(PancakeInboxChat $conversation, int $loaded = 0): array
    {
        $page = PancakePage::where('page_id', $conversation->page_id)->firstOrFail();

        return Cache::remember("pancake-inbox.chat.{$conversation->id}.{$loaded}", self::CHAT_SECONDS,
            fn () => $this->pancake->conversationMessages($page, $conversation->conversation_id, $loaded));
    }

    /**
     * Active pages Pancake refused at the last sync (usually a renewed token), by name.
     *
     * @return list<string>
     */
    public function failedPages(): array
    {
        return Cache::get(self::FAILED_KEY, []);
    }

    /** When the last sync finished (unix seconds), or null before the first. */
    public function syncedAt(): ?int
    {
        return Cache::get(self::SYNCED_KEY);
    }

    /**
     * @param  array{page?: ?string, q?: ?string}  $filters
     * @return Builder<PancakeInboxChat>
     */
    private function query(array $filters): Builder
    {
        $search = trim((string) ($filters['q'] ?? ''));
        $digits = LeadGenerator::normalizePhone($search);

        return PancakeInboxChat::query()
            ->whereIn('page_id', PancakePage::active()->select('page_id'))
            ->when($filters['page'] ?? null, fn ($query, string $page) => $query->where('page_id', $page))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('customer_name', 'like', '%'.addcslashes($search, '%_\\').'%')
                ->when(strlen($digits) >= 4, fn ($query) => $query->orWhere('phone_key', 'like', '%'.$digits.'%'))));
    }

    /**
     * Read the changed conversations and save those of delivered customers.
     */
    private function pull(): int
    {
        $pages = PancakePage::active()->get()->filter(fn (PancakePage $page) => filled($page->access_token))->values();
        $now = now()->getTimestamp();
        $since = Cache::get(self::SINCE_KEY, []);
        $first = $pages->reject(fn (PancakePage $page) => isset($since[$page->page_id]))->take(self::FIRST_PAGES_PER_SYNC);
        $later = $pages->filter(fn (PancakePage $page) => isset($since[$page->page_id]));

        $from = $pages->mapWithKeys(fn (PancakePage $page) => [$page->page_id => isset($since[$page->page_id])
            ? $since[$page->page_id] - self::OVERLAP_SECONDS
            : $now - self::FIRST_HOURS * 3600])->all();

        $conversations = [];
        $failed = [];
        foreach ([[$first, self::MAX_FIRST], [$later, self::MAX_CHANGED]] as [$group, $max]) {
            if ($group->isNotEmpty()) {
                $result = $this->pancake->inboxConversations($group, $from, $now, $max);
                $conversations += $result['conversations'];
                $failed += $result['failed'];
            }
        }

        $saved = $this->save($conversations);

        foreach (array_keys($conversations) as $pageId) {
            $since[$pageId] = $now;
        }
        Cache::forever(self::SINCE_KEY, $since);
        Cache::forever(self::FAILED_KEY, $pages->filter(fn (PancakePage $page) => isset($failed[$page->page_id]))->pluck('name')->values()->all());
        Cache::forever(self::SYNCED_KEY, $now);

        return $saved;
    }

    /**
     * Save the conversations whose customer left a phone number that has a delivered order.
     *
     * @param  array<string, list<array{id: string, name: ?string, phone_keys: list<string>, snippet: ?string, updated_at: ?string, seen: bool, from_customer: bool, tags: list<string>}>>  $byPage
     */
    private function save(array $byPage): int
    {
        $phoneKeys = collect($byPage)->flatten(1)->pluck('phone_keys')->flatten()->unique()->values();
        $delivered = $phoneKeys->chunk(1000)
            ->flatMap(fn (Collection $keys) => PancakeOrder::where('status', PancakeOrder::DELIVERED)->whereIn('phone_key', $keys->all())->distinct()->pluck('phone_key'))
            ->flip();

        $stamp = now()->toDateTimeString();
        $records = [];
        foreach ($byPage as $pageId => $conversations) {
            foreach ($conversations as $conversation) {
                $phoneKey = collect($conversation['phone_keys'])->first(fn (string $key) => $delivered->has($key));
                if (! $phoneKey || $conversation['id'] === '') {
                    continue;
                }

                $records["{$pageId}|{$conversation['id']}"] = [
                    'page_id' => (string) $pageId,
                    'conversation_id' => $conversation['id'],
                    'customer_name' => $conversation['name'] ? mb_substr($conversation['name'], 0, 255) : null,
                    'phone_key' => $phoneKey,
                    'snippet' => $conversation['snippet'] ? mb_substr($conversation['snippet'], 0, 500) : null,
                    // Pancake sends times in UTC without an offset.
                    'last_message_at' => $conversation['updated_at'] ? CarbonImmutable::parse($conversation['updated_at'], 'UTC')->toDateTimeString() : null,
                    'last_from_customer' => $conversation['from_customer'],
                    'seen' => $conversation['seen'],
                    'tags' => json_encode($conversation['tags']),
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ];
            }
        }

        foreach (array_chunk(array_values($records), 500) as $chunk) {
            PancakeInboxChat::upsert($chunk, ['page_id', 'conversation_id'],
                ['customer_name', 'phone_key', 'snippet', 'last_message_at', 'last_from_customer', 'seen', 'tags', 'updated_at']);
        }

        return count($records);
    }
}
