<?php

namespace App\Services;

use App\Models\PancakeEngagement;
use App\Models\PancakeOrder;
use App\Models\PancakePage;
use App\Support\PancakeBundle;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class PancakeClient
{
    /** How many order numbers the last ordersByNumber() call couldn't look up (Pancake failed or didn't answer). */
    public int $lastLookupFailures = 0;

    /** @var list<string> Pages whose engagements the last engagements() call skipped, with Pancake's error. */
    public array $lastEngagementFailures = [];

    /** Order fields Segmentation Productivity and Conversion Breakdown use; asked for with fields[] since full orders are large. */
    private const ORDER_FIELDS = [
        'id', 'display_id', 'inserted_at', 'status', 'status_name', 'bill_phone_number', 'bill_full_name',
        'customer', 'total_price', 'total_discount', 'page', 'page_id', 'account', 'account_name', 'conversation_id', 'assigning_seller', 'tags', 'items',
        'note',
    ];

    /**
     * What a refresh of changed orders keeps: tags, status, seller and amount, with the internal note for Product Target
     * Market's ages, and the order's page and account for an order transferred to a CRA page (PancakeSync::transferredPage).
     */
    private const CHANGE_FIELDS = ['id', 'display_id', 'tags', 'status', 'status_name', 'assigning_seller', 'total_price', 'total_discount', 'items', 'inserted_at', 'bill_phone_number', 'note',
        'page_id', 'account', 'account_name'];

    /** Conversation fields Pancake Chats → Inbox reads (inboxConversations). */
    private const INBOX_FIELDS = 'id,tags,seen,from,snippet,updated_at,last_sent_by,has_phone,recent_phone_numbers';

    /** Pages read at once by inboxConversations. */
    private const INBOX_PARALLEL = 10;

    /**
     * Chat → Analytics → Engagements → Customer engagement for one day, per
     * staff account, summed over every active page in Settings → Pancake Pages.
     *
     * Filtering the API by user_ids returns zeros, so each page is read
     * unfiltered and its users_engagements list is used instead.
     *
     * @return array<string, array{name: string, engagements: int}> keyed by Pancake user id
     */
    public function engagements(CarbonImmutable $day): array
    {
        $pages = PancakePage::active()->get();

        if ($pages->isEmpty()) {
            throw new RuntimeException('No active Pancake pages. Add them in Settings → Pancake Pages.');
        }

        $staff = [];
        $this->lastEngagementFailures = [];

        foreach ($pages as $page) {
            $response = $this->engagementRequest($page, $day);

            // One broken page is skipped (and named) so the other pages' engagements still count.
            if ($response->failed() || ! $response->json('success')) {
                $this->lastEngagementFailures[] = "{$page->name} ({$page->page_id}): HTTP {$response->status()}";

                continue;
            }

            foreach ($response->json('users_engagements') ?? [] as $row) {
                $id = (string) ($row['user_id'] ?? '');

                if ($id === '') {
                    continue;
                }

                $staff[$id] ??= ['name' => (string) ($row['name'] ?? ''), 'engagements' => 0];
                $staff[$id]['engagements'] += (int) ($row['total_engagement'] ?? 0);
            }
        }

        if (count($this->lastEngagementFailures) === $pages->count()) {
            throw new RuntimeException('Pancake engagements failed for every page: '.implode('; ', $this->lastEngagementFailures));
        }

        return $staff;
    }

    /**
     * Whether Pancake accepts the page's token: one engagements request for today.
     *
     * @return array{0: bool, 1: string}
     */
    public function checkPage(PancakePage $page): array
    {
        try {
            $response = $this->engagementRequest($page, CarbonImmutable::now(config('segmentation.timezone')));
        } catch (\Throwable $e) {
            return [false, "Couldn't reach Pancake: {$e->getMessage()}"];
        }

        if ($response->json('success')) {
            return [true, 'Connected: Pancake accepted the token.'];
        }

        return [false, 'Pancake refused the token (HTTP '.$response->status().'). Check the page ID and copy a fresh page access token from Pancake → Settings → Tools.'];
    }

    /**
     * The page's conversations with a phone number created from $from to $to, or with $byUpdate
     * the ones changed in that time (whenever created). Pancake allows under a month per request
     * and sends 200 conversations a page.
     *
     * @return list<array{conversation_id: string, started_at: string, phone_keys: list<string>, tags: list<string>}>
     */
    public function conversations(PancakePage $page, CarbonImmutable $from, CarbonImmutable $to, bool $byUpdate = false): array
    {
        $conversations = [];
        $pageNumber = 1;

        do {
            $response = Http::acceptJson()
                ->timeout(300)
                ->retry(3, 2000, throw: false)
                ->get(rtrim(config('services.pancake.chat_url'), '/')."/pages/{$page->page_id}/conversations", array_filter([
                    'page_access_token' => $page->access_token,
                    'page_number' => $pageNumber,
                    'since' => $from->getTimestamp(),
                    'until' => $to->getTimestamp(),
                    // Ordering by update makes since/until filter by update time too.
                    'order_by' => $byUpdate ? 'updated_at' : null,
                ]));

            if ($response->failed() || ! $response->json('success')) {
                throw new RuntimeException("Pancake conversations for {$page->name} returned HTTP {$response->status()}: ".($response->json('message') ?? 'unknown error'));
            }

            $batch = $response->json('conversations') ?? [];

            foreach ($batch as $conversation) {
                $phoneKeys = collect($conversation['recent_phone_numbers'] ?? [])
                    ->map(fn ($phone) => LeadGenerator::normalizePhone((string) (is_array($phone) ? ($phone['phone_number'] ?? '') : $phone)))
                    ->filter(fn (string $key) => strlen($key) === 10)
                    ->unique()->values()->all();

                if (! ($conversation['has_phone'] ?? false) || $phoneKeys === [] || empty($conversation['inserted_at'])) {
                    continue;
                }

                $conversations[] = [
                    'conversation_id' => (string) $conversation['id'],
                    // Pancake sends inserted_at in UTC without an offset.
                    'started_at' => CarbonImmutable::parse($conversation['inserted_at'], 'UTC')->toDateTimeString(),
                    'phone_keys' => $phoneKeys,
                    'tags' => collect($conversation['tags'] ?? [])
                        ->map(fn ($tag) => strtoupper(trim((string) (is_array($tag) ? ($tag['text'] ?? '') : $tag))))
                        ->filter()->unique()->values()->all(),
                ];
            }

            $pageNumber++;
        } while (count($batch) >= 200);

        return $conversations;
    }

    /**
     * Pancake Chats → Inbox: each page's conversations changed from its time in $since (unix seconds, by page_id) to
     * $until, newest first, at most $maxPerPage a page. Only the fields the inbox shows are asked for: a full page of
     * 200 conversations is about 3.5 MB (tag and assignee histories), trimmed it is about 0.2 MB. Pages are read
     * INBOX_PARALLEL at a time so memory stays small; a page Pancake refuses (an expired token) is named in failed.
     *
     * @param  iterable<PancakePage>  $pages
     * @param  array<string, int>  $since
     * @return array{conversations: array<string, list<array{id: string, name: ?string, phone_keys: list<string>, snippet: ?string, updated_at: ?string, seen: bool, from_customer: bool, tags: list<string>}>>, failed: array<string, string>}
     */
    public function inboxConversations(iterable $pages, array $since, int $until, int $maxPerPage = 200): array
    {
        $result = ['conversations' => [], 'failed' => []];

        foreach (collect($pages)->chunk(self::INBOX_PARALLEL) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => $chunk->map(fn (PancakePage $page) => $pool->as($page->page_id)
                ->acceptJson()->timeout(20)
                ->get($this->inboxConversationsUrl($page), $this->inboxConversationsQuery($page, $since[$page->page_id] ?? $until - 3600, $until, 1)))->all());

            foreach ($chunk as $page) {
                $response = $responses[$page->page_id] ?? null;
                $pageNumber = 1;
                $rows = [];

                while (true) {
                    if (! $response instanceof Response || $response->failed() || ! $response->json('success')) {
                        $result['failed'][$page->page_id] = $response instanceof Response
                            ? (string) ($response->json('message') ?? 'Pancake didn\'t answer properly (HTTP '.$response->status().')')
                            : 'No answer from Pancake';
                        break;
                    }

                    $batch = $response->json('conversations') ?? [];
                    foreach ($batch as $conversation) {
                        $rows[] = $this->inboxConversation($conversation);
                    }

                    if (count($batch) < 200 || count($rows) >= $maxPerPage) {
                        break;
                    }

                    $pageNumber++;
                    $response = rescue(fn () => Http::acceptJson()->timeout(20)
                        ->get($this->inboxConversationsUrl($page), $this->inboxConversationsQuery($page, $since[$page->page_id] ?? $until - 3600, $until, $pageNumber)), null, false);
                }

                if (! isset($result['failed'][$page->page_id])) {
                    $result['conversations'][$page->page_id] = array_slice($rows, 0, $maxPerPage);
                }
            }

            unset($responses);
        }

        return $result;
    }

    /**
     * A conversation's latest messages, oldest first: Pancake sends 30 at a time, and with $loaded (how many are
     * already shown) the 30 before those. Pancake sends the text as HTML with original_message as typed.
     *
     * @return list<array{id: string, text: string, at: ?string, from_page: bool, by: ?string, attachments: list<array{type: string, url: ?string}>}>
     *
     * @throws RuntimeException when Pancake can't be read
     */
    public function conversationMessages(PancakePage $page, string $conversationId, int $loaded = 0): array
    {
        $response = Http::acceptJson()->timeout(20)->retry(2, 500, throw: false)
            ->get(rtrim(config('services.pancake.chat_url'), '/')."/pages/{$page->page_id}/conversations/".rawurlencode($conversationId).'/messages', array_filter([
                'page_access_token' => $page->access_token,
                'current_count' => $loaded ?: null,
            ]));

        if ($response->failed() || ! $response->json('success')) {
            throw new RuntimeException('Pancake didn\'t send this chat ('.($response->json('message') ?? 'HTTP '.$response->status()).').');
        }

        return collect($response->json('messages') ?? [])
            ->reject(fn (array $message) => $message['is_removed'] ?? false)
            ->sortBy(fn (array $message) => (string) ($message['inserted_at'] ?? ''))
            ->map(fn (array $message) => [
                'id' => (string) ($message['id'] ?? ''),
                'text' => trim((string) ($message['original_message'] ?? '') ?: html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</div>', '</p>'], "\n", (string) ($message['message'] ?? ''))), ENT_QUOTES | ENT_HTML5)),
                'at' => $message['inserted_at'] ?? null,
                'from_page' => (string) ($message['from']['id'] ?? '') === (string) $page->page_id,
                'by' => ($message['from']['admin_name'] ?? null) ?: null,
                'attachments' => collect($message['attachments'] ?? [])->map(fn (array $attachment) => [
                    'type' => (string) ($attachment['type'] ?? 'file'),
                    'url' => is_string($attachment['url'] ?? null) && str_starts_with($attachment['url'], 'https://') ? $attachment['url'] : null,
                ])->values()->all(),
            ])->values()->all();
    }

    private function inboxConversationsUrl(PancakePage $page): string
    {
        return rtrim(config('services.pancake.chat_url'), '/')."/pages/{$page->page_id}/conversations";
    }

    /**
     * @return array<string, int|string|null>
     */
    private function inboxConversationsQuery(PancakePage $page, int $since, int $until, int $pageNumber): array
    {
        return [
            'page_access_token' => $page->access_token,
            'since' => $since,
            'until' => $until,
            'page_number' => $pageNumber,
            // Ordering by update makes since/until filter by update time, newest first.
            'order_by' => 'updated_at',
            'fields' => self::INBOX_FIELDS,
        ];
    }

    /**
     * @param  array<string, mixed>  $conversation
     * @return array{id: string, name: ?string, phone_keys: list<string>, snippet: ?string, updated_at: ?string, seen: bool, from_customer: bool, tags: list<string>}
     */
    private function inboxConversation(array $conversation): array
    {
        $customerId = (string) ($conversation['from']['id'] ?? '');

        return [
            'id' => (string) ($conversation['id'] ?? ''),
            'name' => ($conversation['from']['name'] ?? null) ?: null,
            'phone_keys' => ($conversation['has_phone'] ?? false) ? collect($conversation['recent_phone_numbers'] ?? [])
                ->map(fn ($phone) => LeadGenerator::normalizePhone((string) (is_array($phone) ? ($phone['phone_number'] ?? '') : $phone)))
                ->filter(fn (string $key) => strlen($key) === 10)
                ->unique()->values()->all() : [],
            'snippet' => ($conversation['snippet'] ?? null) ?: null,
            'updated_at' => $conversation['updated_at'] ?? null,
            'seen' => (bool) ($conversation['seen'] ?? false),
            // The customer wrote last when the last sender is the chat's customer (not a page admin, bot or broadcast).
            'from_customer' => $customerId !== '' && (string) ($conversation['last_sent_by']['id'] ?? '') === $customerId,
            'tags' => collect($conversation['tags'] ?? [])
                ->map(fn ($tag) => strtoupper(trim((string) (is_array($tag) ? ($tag['text'] ?? '') : $tag))))
                ->filter()->unique()->values()->all(),
        ];
    }

    /**
     * The page's Customer engagement (Pancake → Analytics → Engagements, the "total" series) from $from to $to
     * (whole days, segmentation timezone), summed.
     */
    public function pageEngagements(PancakePage $page, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $response = Http::acceptJson()
            ->timeout(120)
            ->retry(3, 2000, throw: false)
            ->get(rtrim(config('services.pancake.chat_url'), '/')."/pages/{$page->page_id}/statistics/customer_engagements", [
                'page_access_token' => $page->access_token,
                'date_range' => $from->format('d/m/Y').' 00:00:00 - '.$to->format('d/m/Y').' 23:59:59',
            ]);

        if ($response->failed() || ! $response->json('success')) {
            throw new RuntimeException("Pancake engagements for {$page->name} returned HTTP {$response->status()}: ".($response->json('message') ?? 'unknown error'));
        }

        $total = collect($response->json('data.series') ?? [])->firstWhere('name', 'total');

        return (int) array_sum($total['data'] ?? []);
    }

    private function engagementRequest(PancakePage $page, CarbonImmutable $day): Response
    {
        return Http::acceptJson()
            ->timeout(60)
            ->retry(2, 1000, throw: false)
            ->get(rtrim(config('services.pancake.chat_url'), '/')."/pages/{$page->page_id}/statistics/customer_engagements", [
                'page_access_token' => $page->access_token,
                'date_range' => $day->format('d/m/Y').' 00:00:00 - '.$day->format('d/m/Y').' 23:59:59',
            ]);
    }

    /**
     * Orders that became Delivered on $day and still are (a later return drops
     * them), with their items, for the lead fallback.
     *
     * @return list<array{order_id: string, tracking_number: ?string, customer_name: string, phone_number: string, items: list<array{name: string, qty: int}>}>
     */
    public function deliveredOrders(CarbonImmutable $day): array
    {
        $start = CarbonImmutable::parse($day->toDateString(), config('segmentation.timezone'));
        $fields = ['display_id', 'id', 'status', 'bill_phone_number', 'bill_full_name', 'customer', 'items', 'partner'];
        $orders = [];
        $page = 1;

        do {
            $body = $this->posPage([
                'page_size' => 100,
                'page_number' => $page,
                'startDateTime' => $start->getTimestamp(),
                'endDateTime' => $start->endOfDay()->getTimestamp(),
                // Filter by the time the order's status became 3 (Delivered).
                'updateStatus' => '3',
            ], $fields);

            foreach ($body['data'] ?? [] as $order) {
                if ((int) ($order['status'] ?? 0) !== 3) {
                    continue;
                }

                $orders[] = [
                    'order_id' => (string) ($order['display_id'] ?? $order['id']),
                    'tracking_number' => $order['partner']['extend_code'] ?? null,
                    'customer_name' => trim($order['bill_full_name'] ?? ($order['customer']['name'] ?? '')),
                    'phone_number' => (string) ($order['bill_phone_number'] ?? ($order['customer']['phone_numbers'][0] ?? '')),
                    'items' => self::slimItems($order['items'] ?? []),
                ];
            }

            $totalPages = (int) ($body['total_pages'] ?? 1);
            $page++;
        } while ($page <= $totalPages);

        return $orders;
    }

    /**
     * Every POS order of each contact number (last 10 digits), all time, found with Pancake's
     * order search, ten numbers at a time. Numbers whose search fails are left out.
     *
     * @param  list<string>  $phoneKeys
     * @return array<string, list<array{display_id?: int|string, inserted_at?: string, status?: int, bill_phone_number?: string, assigning_seller?: array}>>
     */
    public function ordersByPhone(array $phoneKeys): array
    {
        $fields = ['display_id', 'id', 'inserted_at', 'status', 'bill_phone_number', 'customer', 'assigning_seller'];
        $found = [];

        foreach (array_chunk(array_values(array_unique($phoneKeys)), 10) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $phone) => $pool->as($phone)->timeout(60)->get($this->posOrdersUrl(['search' => $phone, 'page_size' => 200], $fields)),
                $chunk,
            ));

            foreach ($chunk as $phone) {
                $response = $responses[$phone] ?? null;

                if (! $response instanceof Response || $response->failed() || ! $response->json('success')) {
                    continue;
                }

                // The search also matches notes and other numbers containing these digits; keep this customer's orders.
                $found[$phone] = collect($response->json('data') ?? [])
                    ->filter(fn (array $order) => LeadGenerator::normalizePhone((string) ($order['bill_phone_number'] ?? ($order['customer']['phone_numbers'][0] ?? ''))) === $phone)
                    ->map(fn (array $order) => array_intersect_key($order, array_flip($fields)))
                    ->values()->all();
            }
        }

        return $found;
    }

    /**
     * Whole orders (orders()' shape) that became Delivered on $day and still are, for the
     * Customer Database's days before the logistics report starts.
     *
     * @return list<array<string, mixed>>
     */
    public function deliveredOn(CarbonImmutable $day): array
    {
        $start = CarbonImmutable::parse($day->toDateString(), config('segmentation.timezone'));
        $orders = [];
        $page = 1;

        do {
            $body = $this->posPage([
                'page_size' => 100,
                'page_number' => $page,
                'startDateTime' => $start->getTimestamp(),
                'endDateTime' => $start->endOfDay()->getTimestamp(),
                'updateStatus' => '3',
            ], self::ORDER_FIELDS);

            foreach ($body['data'] ?? [] as $order) {
                if ((int) ($order['status'] ?? 0) === 3) {
                    $order['items'] = self::slimItems($order['items'] ?? []);
                    $orders[] = array_intersect_key($order, array_flip(self::ORDER_FIELDS));
                }
            }

            $totalPages = (int) ($body['total_pages'] ?? 1);
            unset($body);
            $page++;
        } while ($page <= $totalPages);

        return $orders;
    }

    /**
     * An order's items as product name and quantity, with what Pancake's own Product Performance counts when it is
     * there: pieces in the variation (a bundle's code starts with them: "5 Pterygium Drops" = 5), its price and its
     * cost, each per item. With $withHandler, also the item's handler (the item's own assigned seller in Pancake, which can
     * differ from the order's assignee) as a staff key and Pancake id: PancakeSync::sellerOf() counts the order for them.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array{name: string, qty: int, pieces?: int, price?: float, cost?: float, handler?: string, handler_id?: string}>
     */
    private static function slimItems(array $items, bool $withHandler = false): array
    {
        return collect($items)->map(function (array $item) use ($withHandler) {
            $variation = $item['variation_info'] ?? [];
            $pieces = preg_match('/^\s*(\d{1,3})\s+\pL/u', (string) ($variation['custom_id'] ?? ''), $match) ? (int) $match[1] : null;

            return array_filter([
                'name' => trim((string) ($variation['name'] ?? '')),
                'qty' => max(1, (int) ($item['quantity'] ?? 1)),
                'pieces' => $pieces > 0 ? $pieces : null,
                'price' => isset($variation['retail_price']) ? (float) $variation['retail_price'] : null,
                'cost' => isset($variation['exact_price']) ? (float) $variation['exact_price'] : null,
                'handler' => $withHandler && ! empty($item['assigning_seller']['name']) ? PancakeEngagement::staffKey($item['assigning_seller']['name']) : null,
                'handler_id' => $withHandler && ! empty($item['assigning_seller']['name']) && isset($item['assigning_seller']['id'])
                    ? (string) $item['assigning_seller']['id'] : null,
            ], fn ($value) => $value !== null);
        })->filter(fn (array $item) => ($item['name'] ?? '') !== '')->values()->all();
    }

    /**
     * The shop's current POS order tags (ids as keys), kept an hour; null when Pancake can't be read.
     *
     * @return array<int, true>|null
     */
    public function shopTagIds(): ?array
    {
        $tags = rescue(fn () => Cache::remember('pancake.shop-tag-ids', now()->addHour(), function () {
            $response = Http::connectTimeout(10)->timeout(30)->get(str_replace('/orders?', '/orders/tags?', $this->posOrdersUrl([], [])));

            return $response->successful() ? collect($response->json('data') ?? [])->pluck('id')->map(fn ($id) => (int) $id)->filter()->values()->all() : null;
        }), null, false);

        return $tags === null ? null : array_fill_keys($tags, true);
    }

    /**
     * One page of POS orders with only $fields, authenticated with the access token or API key.
     *
     * @param  array<string, mixed>  $query
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function posPage(array $query, array $fields): array
    {
        // No Accept: application/json here; with it the POS API stalls mid-response.
        $response = Http::timeout(90)->retry(3, 2000, throw: false)->get($this->posOrdersUrl($query, $fields));
        $body = $response->json();

        if ($response->failed() || ! ($body['success'] ?? false)) {
            throw new RuntimeException("Pancake POS orders returned HTTP {$response->status()}: ".($body['message'] ?? 'unknown error'));
        }

        return $body;
    }

    /**
     * The POS credential: the shop's API key, else a user access token. A user token stops working when that user
     * logs out everywhere or changes their password; the shop's key doesn't, so it comes first.
     *
     * @return array{api_key: ?string}|array{access_token: ?string}
     */
    public static function posAuth(): array
    {
        return config('services.pancake.key')
            ? ['api_key' => config('services.pancake.key')]
            : ['access_token' => config('services.pancake.access_token')];
    }

    /**
     * The POS orders URL with the shop's credentials, $query and the $fields to return.
     *
     * @param  array<string, mixed>  $query
     * @param  list<string>  $fields
     */
    private function posOrdersUrl(array $query, array $fields): string
    {
        $shop = config('services.pancake.shop_id');
        $auth = self::posAuth();

        if (! reset($auth) || ! $shop) {
            throw new RuntimeException('PANCAKE_SHOP_ID and either PANCAKE_API_KEY or PANCAKE_ACCESS_TOKEN must be set.');
        }

        return rtrim(config('services.pancake.pos_url'), '/')."/shops/{$shop}/orders?".http_build_query([...$auth, ...$query])
            .'&'.collect($fields)->map(fn (string $field) => 'fields[]='.$field)->join('&');
    }

    /**
     * Every POS order changed on $day (segmentation timezone), whenever it was created: only its id,
     * tags, status, seller and amount (total, discount, items). Catches CRD tags added or changed and
     * prices edited days after the order was placed. With $since, only the changes from then to the end of $day.
     *
     * @return list<array{display_id?: int|string, id?: string, tags?: list<mixed>, status?: int, status_name?: string, total_price?: int|float, total_discount?: int|float, items?: list<array<string, mixed>>}>
     */
    public function updatedOrders(CarbonImmutable $day, ?CarbonImmutable $since = null): array
    {
        $start = CarbonImmutable::parse($day->toDateString(), config('segmentation.timezone'));
        $from = $since && $since->greaterThan($start) ? $since : $start;
        $orders = [];
        $page = 1;

        do {
            $body = $this->posPage([
                'page_size' => 50,
                'page_number' => $page,
                'startDateTime' => $from->getTimestamp(),
                'endDateTime' => $start->endOfDay()->getTimestamp(),
                'updateStatus' => 'updated_at',
            ], self::CHANGE_FIELDS);

            // Pancake ignores fields[] here and sends whole orders; keep only these so a busy day fits in memory.
            foreach ($body['data'] ?? [] as $order) {
                if (isset($order['items'])) {
                    $order['items'] = self::slimItems($order['items'], withHandler: true);
                }
                $orders[] = array_intersect_key($order, array_flip(self::CHANGE_FIELDS));
            }

            $totalPages = (int) ($body['total_pages'] ?? 1);
            unset($body);
            $page++;
        } while ($page <= $totalPages);

        return $orders;
    }

    /**
     * The current id, tags and status of the orders with these order numbers (display_id), found with
     * Pancake's order search, ten at a time; a number the search misses is opened by number (ordersOpenedByNumber()).
     * Numbers Pancake has no order for, or that fail, are left out; failures are counted in $lastLookupFailures and logged.
     * With $full, whole orders in orders()' shape (amount, seller, items…).
     *
     * @param  list<string>  $numbers
     * @return list<array{display_id?: int|string, id?: string, tags?: list<mixed>, status?: int, status_name?: string}>
     */
    public function ordersByNumber(array $numbers, bool $full = false): array
    {
        $orders = [];
        $failed = [];
        $found = [];
        $fields = $full ? self::ORDER_FIELDS : self::CHANGE_FIELDS;

        foreach (array_chunk(array_values(array_unique($numbers)), 10) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $number) => $pool->as($number)->timeout(60)->get($this->posOrdersUrl(['search' => $number], $fields)),
                $chunk,
            ));

            foreach ($chunk as $number) {
                $response = $responses[$number] ?? null;

                if (! $response instanceof Response || $response->failed()) {
                    $failed[$number] = $response instanceof Response
                        ? 'HTTP '.$response->status().': '.mb_substr($response->body(), 0, 200)
                        : ($response instanceof \Throwable ? $response->getMessage() : 'no response');

                    continue;
                }

                // The search also matches phone numbers and notes; keep the order with this number. With the
                // API key there is no display_id and id (= system_id) is the number; with an access token the
                // number is display_id.
                $order = collect($response->json('data') ?? [])
                    ->map(fn (array $order) => [...$order, 'display_id' => $order['display_id'] ?? $order['system_id'] ?? $order['id'] ?? null])
                    ->first(fn (array $order) => (string) ($order['display_id'] ?? '') === $number);

                if ($order) {
                    if (isset($order['items'])) {
                        $order['items'] = self::slimItems($order['items'] ?? [], withHandler: true);
                    }
                    $orders[] = array_intersect_key($order, array_flip($fields));
                    $found[$number] = true;
                }
            }
        }

        // Pancake's search sometimes leaves new orders out (2 Jan 2027): the ones it didn't find are opened by number,
        // so a hidden order is never taken for a removed one.
        $notFound = array_values(array_diff(array_map('strval', array_unique($numbers)), array_keys($found), array_map('strval', array_keys($failed))));

        if ($notFound !== []) {
            $opened = $this->ordersOpenedByNumber($notFound, $full);
            $failed += array_fill_keys(array_diff($notFound, array_map('strval', array_keys($opened))), 'not opened by number');
            array_push($orders, ...array_values(array_filter($opened)));
        }

        $this->lastLookupFailures = count($failed);

        if ($failed) {
            Log::warning('Pancake order lookup failed', ['failed' => count($failed), 'of' => count($numbers), 'first' => array_key_first($failed), 'error' => reset($failed)]);
        }

        return $orders;
    }

    /**
     * Orders opened one by one by their order number, not through the order list or search, which sometimes leave new
     * orders out (2 Jan 2027). Keyed by number: the order in ordersByNumber()'s shape, or null when Pancake has no order
     * with that number ("You do not have permission to view this order"). A number whose request failed is left out.
     * A removed order comes back with status 7 (Deleted), like any other.
     *
     * @param  list<string>  $numbers
     * @return array<string, array<string, mixed>|null>
     */
    public function ordersOpenedByNumber(array $numbers, bool $full = true): array
    {
        $fields = array_flip($full ? self::ORDER_FIELDS : self::CHANGE_FIELDS);
        $opened = [];

        foreach (array_chunk(array_values(array_unique(array_map('strval', $numbers))), 10) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $number) => $pool->as($number)->connectTimeout(10)->timeout(30)->get($this->posOrderUrl($number)),
                $chunk,
            ));

            foreach ($chunk as $number) {
                $response = $responses[$number] ?? null;

                if (! $response instanceof Response || $response->failed()) {
                    continue;
                }

                $order = $response->json('data');

                if ($response->json('success') === true && is_array($order) && (string) ($order['id'] ?? '') === $number) {
                    $order['display_id'] ??= $order['id'];
                    $order['items'] = self::slimItems($order['items'] ?? [], withHandler: true);
                    $opened[$number] = array_intersect_key($order, $fields);
                } elseif ($response->json('success') === false && str_contains((string) $response->json('message'), 'permission to view this order')) {
                    $opened[$number] = null;
                }
            }
        }

        return $opened;
    }

    /**
     * Add a tag to one POS order, keeping its other tags, then read the order back to confirm the tags saved and that its
     * status, amount, number and items didn't change. Never retried, since it writes to Pancake. An order that already
     * has the tag isn't written.
     *
     * @return array{before: list<int>, after: list<int>}
     *
     * @throws RuntimeException when the order can't be found, the update is refused, or the read-back doesn't match
     */
    public function addOrderTag(string $orderNumber, int $tagId): array
    {
        return $this->changeOrderTag($orderNumber, $tagId, add: true);
    }

    /**
     * Take a tag off one POS order, keeping its other tags, checked the same way as addOrderTag. An order without the
     * tag isn't written.
     *
     * @return array{before: list<int>, after: list<int>}
     *
     * @throws RuntimeException when the order can't be found, the update is refused, or the read-back doesn't match
     */
    public function removeOrderTag(string $orderNumber, int $tagId): array
    {
        return $this->changeOrderTag($orderNumber, $tagId, add: false);
    }

    /**
     * @return array{before: list<int>, after: list<int>}
     */
    private function changeOrderTag(string $orderNumber, int $tagId, bool $add): array
    {
        $orderId = $this->ordersByNumber([$orderNumber])[0]['id'] ?? null;

        if ($orderId === null) {
            throw new RuntimeException($this->lastLookupFailures > 0
                ? "Couldn't reach Pancake to find order #{$orderNumber}. Nothing was changed."
                : "Order #{$orderNumber} wasn't found in Pancake. Nothing was changed.");
        }

        $url = $this->posOrderUrl($orderId);
        $before = $this->readOrder($url, $orderNumber);
        $tagsBefore = self::tagIds($before);

        if (in_array($tagId, $tagsBefore, true) === $add) {
            return ['before' => $tagsBefore, 'after' => $tagsBefore];
        }

        $tagsWanted = $add ? [...$tagsBefore, $tagId] : array_values(array_diff($tagsBefore, [$tagId]));
        $response = Http::connectTimeout(10)->timeout(60)->put($url, ['tags' => $tagsWanted]);

        if ($response->failed() || ! $response->json('success')) {
            throw new RuntimeException('Pancake refused '.($add ? 'the tag on' : 'to take the tag off')." order #{$orderNumber} (HTTP {$response->status()}): ".($response->json('message') ?? 'unknown error'));
        }

        $after = $this->readOrder($url, $orderNumber);
        $tagsAfter = self::tagIds($after);

        // Pancake drops tags deleted from the shop whenever an order is saved: those may go missing, nothing else may change.
        $missing = array_diff($tagsWanted, $tagsAfter);
        $shopTags = $missing === [] ? null : $this->shopTagIds();
        if ($shopTags !== null) {
            $missing = array_filter($missing, fn (int $id) => isset($shopTags[$id]));
        }

        if ($missing !== [] || array_diff($tagsAfter, $tagsWanted) !== []) {
            throw new RuntimeException("Order #{$orderNumber}'s tags didn't save as expected. Check the order in Pancake: it had [".implode(', ', $tagsBefore).'] and now has ['.implode(', ', $tagsAfter).'].');
        }

        $changed = collect(['status', 'total_price', 'bill_phone_number'])
            ->reject(fn (string $field) => ($before[$field] ?? null) == ($after[$field] ?? null))
            ->when(count($before['items'] ?? []) !== count($after['items'] ?? []), fn ($fields) => $fields->push('items'));

        if ($changed->isNotEmpty()) {
            throw new RuntimeException('The tag '.($add ? 'saved on' : 'came off')." order #{$orderNumber}, but its {$changed->implode(', ')} also changed. Check the order in Pancake.");
        }

        return ['before' => $tagsBefore, 'after' => $tagsAfter];
    }

    /**
     * The customer's Messenger chat on $pageId, from their newest POS order on that page that has one: a new order sent
     * with it shows in that chat's Recent orders in Pancake. Null when none of their orders there came from a chat.
     *
     * @return array{conversation_id: string, post_id: ?string, customer_id: ?string}|null
     *
     * @throws RuntimeException when Pancake can't be read
     */
    public function chatLinkFor(string $phoneKey, string $pageId): ?array
    {
        $response = Http::connectTimeout(10)->timeout(60)->get($this->posOrdersUrl(['search' => $phoneKey, 'page_size' => 30], [
            'id', 'inserted_at', 'bill_phone_number', 'page_id', 'account', 'conversation_id', 'post_id', 'customer',
        ]));

        if ($response->failed()) {
            throw new RuntimeException("Couldn't read the customer's chat from Pancake (HTTP {$response->status()}). Nothing was created.");
        }

        $order = collect($response->json('data') ?? [])
            ->filter(fn (array $order) => ! empty($order['conversation_id'])
                && in_array($pageId, [(string) ($order['page_id'] ?? ''), (string) ($order['account'] ?? '')], true)
                && str_starts_with((string) $order['conversation_id'], $pageId.'_')
                && str_ends_with(preg_replace('/\D+/', '', (string) ($order['bill_phone_number'] ?? '')), $phoneKey))
            ->sortByDesc(fn (array $order) => (string) ($order['inserted_at'] ?? ''))
            ->first();

        return $order ? [
            'conversation_id' => (string) $order['conversation_id'],
            'post_id' => $order['post_id'] ?? null,
            'customer_id' => $order['customer']['id'] ?? null,
        ] : null;
    }

    /**
     * A customer's latest order in Pancake POS that isn't canceled or deleted, found by their number (10 digits), with
     * what Create order copies: items with their variation ids, address and location ids, page, warehouse and shipping
     * fee. Null when they have none.
     *
     * @return array<string, mixed>|null
     */
    public function latestOrderForPhone(string $phoneKey): ?array
    {
        $response = Http::connectTimeout(10)->timeout(60)->get($this->posOrdersUrl(['search' => $phoneKey, 'page_size' => 30], [
            'id', 'display_id', 'system_id', 'inserted_at', 'status', 'bill_full_name', 'bill_phone_number', 'page_id', 'warehouse_id',
            'shipping_fee', 'shipping_address', 'items', 'assigning_seller', 'total_price',
        ]));

        if ($response->failed()) {
            throw new RuntimeException("Couldn't read the customer's orders from Pancake (HTTP {$response->status()}).");
        }

        return collect($response->json('data') ?? [])
            ->filter(fn (array $order) => ! in_array((int) ($order['status'] ?? 0), PancakeOrder::NOT_COUNTED_STATUSES, true)
                && str_ends_with(preg_replace('/\D+/', '', (string) ($order['bill_phone_number'] ?? '')), $phoneKey))
            ->sortByDesc(fn (array $order) => (string) ($order['inserted_at'] ?? ''))
            ->first();
    }

    /**
     * The customer's latest POS orders (newest first, deleted ones left out) for Ready to order's Information tab: status
     * and its history, items, address, tags, page, the courier (partner: tracking number, waybill PDF, delivery attempts)
     * and the customer with their notes.
     *
     * @return list<array<string, mixed>>
     *
     * @throws RuntimeException when Pancake can't be read
     */
    public function customerOrders(string $phoneKey, int $limit = 5): array
    {
        $response = Http::connectTimeout(10)->timeout(60)->get($this->posOrdersUrl(['search' => $phoneKey, 'page_size' => 30], [
            'id', 'display_id', 'inserted_at', 'updated_at', 'status', 'status_name', 'status_history', 'bill_full_name', 'bill_phone_number',
            'shipping_address', 'items', 'total_price', 'cod', 'note', 'note_print', 'tags', 'page', 'partner', 'assigning_seller', 'customer',
        ]));

        if ($response->failed() || ! $response->json('success')) {
            throw new RuntimeException("Couldn't read the customer's orders from Pancake (HTTP {$response->status()}).");
        }

        return collect($response->json('data') ?? [])
            ->filter(fn (array $order) => (int) ($order['status'] ?? 0) !== 7
                && str_ends_with(preg_replace('/\D+/', '', (string) ($order['bill_phone_number'] ?? '')), $phoneKey))
            ->sortByDesc(fn (array $order) => (string) ($order['inserted_at'] ?? ''))
            ->take($limit)->values()->all();
    }

    /**
     * Add a note to a POS customer (Pancake's customer id, the customer's "customer_id"), shown in Pancake's Information tab.
     *
     * @throws RuntimeException when Pancake refuses it
     */
    public function addCustomerNote(string $customerId, string $message): void
    {
        $url = str_replace('/orders?', '/customers/'.rawurlencode($customerId).'/create_note?', $this->posOrdersUrl([], []));
        $response = Http::connectTimeout(10)->timeout(30)->post(rtrim($url, '&'), ['message' => $message]);

        if ($response->failed() || ! $response->json('success')) {
            throw new RuntimeException('Pancake didn\'t save the note (HTTP '.$response->status().'): '.($response->json('message') ?? mb_substr($response->body(), 0, 200)));
        }
    }

    /**
     * The shop's products to add to an order, by variation: product name, the variation's label (its bundle code, e.g.
     * "2 AudiCure") and how many pieces it holds (PancakeBundle), variation and product id, retail price in pesos.
     * By product A–Z, then single-product bundles by count, then the rest; kept an hour.
     *
     * @return list<array{variation_id: string, product_id: ?string, name: string, label: string, count: ?int, price: int}>
     */
    public function productVariations(): array
    {
        return Cache::remember('pancake.product-variations.v2', now()->addHour(), function () {
            $url = str_replace('/orders?', '/products/variations?', $this->posOrdersUrl([], []));
            $variations = [];

            for ($page = 1; $page <= 20; $page++) {
                $response = Http::connectTimeout(10)->timeout(60)->get($url.'&'.http_build_query(['page_size' => 200, 'page_number' => $page]));
                if ($response->failed()) {
                    throw new RuntimeException("Couldn't read the shop's products from Pancake (HTTP {$response->status()}).");
                }
                foreach ($response->json('data') ?? [] as $variation) {
                    $name = trim((string) ($variation['product']['name'] ?? $variation['name'] ?? ''));
                    if ($name !== '' && isset($variation['id']) && ! ($variation['is_hidden'] ?? false)) {
                        $label = PancakeBundle::label($variation, $name);
                        $variations[] = ['variation_id' => (string) $variation['id'], 'product_id' => $variation['product_id'] ?? null,
                            'name' => $name, 'label' => $label, 'count' => PancakeBundle::count($label), 'price' => (int) round((float) ($variation['retail_price'] ?? 0))];
                    }
                }
                if ($page >= (int) ($response->json('total_pages') ?? 1)) {
                    break;
                }
            }

            return collect($variations)->sortBy([
                fn (array $a, array $b) => strcasecmp($a['name'], $b['name']),
                fn (array $a, array $b) => [$a['count'] === null, $a['count'] ?? 0] <=> [$b['count'] === null, $b['count'] ?? 0],
                fn (array $a, array $b) => strnatcasecmp($a['label'], $b['label']),
            ])->values()->all();
        });
    }

    /**
     * Create one order in Pancake POS and read it back. Never retried, since it writes to Pancake.
     *
     * @param  array<string, mixed>  $order  Pancake's order fields
     * @return array<string, mixed> the order as Pancake saved it
     *
     * @throws RuntimeException when Pancake refuses it or it can't be read back
     */
    public function createOrder(array $order): array
    {
        $response = Http::connectTimeout(10)->timeout(60)->post(rtrim($this->posOrdersUrl([], []), '&'), $order);

        if ($response->failed() || ! $response->json('success') || ! $response->json('data.id')) {
            throw new RuntimeException('Pancake refused the order (HTTP '.$response->status().'): '.($response->json('message') ?? mb_substr($response->body(), 0, 200)));
        }

        $id = (string) $response->json('data.id');

        return $this->readOrder($this->posOrderUrl($id), $id);
    }

    /**
     * One POS order by its internal id's URL; Pancake's search lags behind a write, so the read-back can't use it.
     *
     * @return array<string, mixed>
     */
    private function readOrder(string $url, string $orderNumber): array
    {
        $response = Http::connectTimeout(10)->timeout(60)->retry(3, 1000, throw: false)->get($url);
        $order = $response->json('data');

        if ($response->failed() || ! $response->json('success') || ! is_array($order)) {
            throw new RuntimeException("Couldn't read order #{$orderNumber} from Pancake (HTTP {$response->status()}). Check the order in Pancake.");
        }

        return $order;
    }

    /**
     * @param  array<string, mixed>  $order
     * @return list<int>
     */
    public static function tagIds(array $order): array
    {
        return collect($order['tags'] ?? [])
            ->map(fn ($tag) => (int) (is_array($tag) ? ($tag['id'] ?? 0) : $tag))
            ->filter()->values()->all();
    }

    /**
     * The URL of one POS order by its internal id (the order number is refused here), with the shop's credentials.
     */
    private function posOrderUrl(int|string $orderId): string
    {
        return str_replace('/orders?', "/orders/{$orderId}?", $this->posOrdersUrl([], []));
    }

    /**
     * The order numbers of every POS order created on one Pancake page in $month (segmentation timezone).
     *
     * @return list<string>
     */
    public function orderNumbersOnPage(string $pageId, CarbonImmutable $month): array
    {
        $shop = config('services.pancake.shop_id');
        $auth = self::posAuth();

        if (! reset($auth) || ! $shop) {
            throw new RuntimeException('PANCAKE_SHOP_ID and either PANCAKE_API_KEY or PANCAKE_ACCESS_TOKEN must be set in .env.');
        }

        $start = CarbonImmutable::parse($month->format('Y-m').'-01', config('segmentation.timezone'));
        $numbers = [];
        $page = 1;

        do {
            $response = Http::timeout(180)
                ->retry(3, 5000, throw: false)
                ->get(rtrim(config('services.pancake.pos_url'), '/')."/shops/{$shop}/orders?".http_build_query([
                    ...$auth,
                    'page_id' => $pageId,
                    'page_size' => 100,
                    'page_number' => $page,
                    'startDateTime' => $start->getTimestamp(),
                    'endDateTime' => $start->endOfMonth()->getTimestamp(),
                    'updateStatus' => 'inserted_at',
                ]).'&fields[]=id&fields[]=display_id');

            $body = $response->json();

            if ($response->failed() || ! ($body['success'] ?? false)) {
                throw new RuntimeException("Pancake POS orders returned HTTP {$response->status()}: ".($body['message'] ?? 'unknown error'));
            }

            foreach ($body['data'] ?? [] as $order) {
                $numbers[] = (string) ($order['display_id'] ?? $order['id']);
            }

            $totalPages = (int) ($body['total_pages'] ?? 1);
            unset($body, $response);
            $page++;
        } while ($page <= $totalPages);

        return $numbers;
    }

    /**
     * Every POS order created on $day (segmentation timezone), trimmed to the
     * fields Segmentation Productivity uses; full orders are large.
     * With $since, only the ones created from then on (the CVR Tracker's quick refresh).
     *
     * @return list<array<string, mixed>>
     */
    public function orders(CarbonImmutable $day, ?CarbonImmutable $since = null): array
    {
        $shop = config('services.pancake.shop_id');
        $auth = self::posAuth();

        if (! reset($auth) || ! $shop) {
            throw new RuntimeException('PANCAKE_SHOP_ID and either PANCAKE_API_KEY or PANCAKE_ACCESS_TOKEN must be set in .env.');
        }

        $start = CarbonImmutable::parse($day->toDateString(), config('segmentation.timezone'));
        $from = $since && $since->greaterThan($start) ? $since : $start;
        $orders = [];
        $page = 1;

        do {
            // No Accept: application/json here; with it the POS API stalls mid-response.
            $response = Http::timeout(90)
                ->retry(3, 2000, throw: false)
                ->get(rtrim(config('services.pancake.pos_url'), '/')."/shops/{$shop}/orders?".http_build_query([
                    ...$auth,
                    'page_size' => 50,
                    'page_number' => $page,
                    'startDateTime' => $from->getTimestamp(),
                    'endDateTime' => $start->endOfDay()->getTimestamp(),
                    'updateStatus' => 'inserted_at',
                ]).'&'.collect(self::ORDER_FIELDS)->map(fn (string $field) => 'fields[]='.$field)->join('&'));

            $body = $response->json();

            if ($response->failed() || ! ($body['success'] ?? false)) {
                throw new RuntimeException("Pancake POS orders returned HTTP {$response->status()}: ".($body['message'] ?? 'unknown error'));
            }

            foreach ($body['data'] ?? [] as $order) {
                // Items carry the whole product record; keep only name and qty.
                $order['items'] = self::slimItems($order['items'] ?? [], withHandler: true);
                $orders[] = array_intersect_key($order, array_flip(self::ORDER_FIELDS));
            }

            $totalPages = (int) ($body['total_pages'] ?? 1);
            unset($body, $response);
            $page++;
        } while ($page <= $totalPages);

        return $orders;
    }
}
