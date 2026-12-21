<?php

namespace App\Services;

use App\Models\BacklogHandout;
use App\Models\Lead;
use App\Models\PancakeOrder;
use App\Models\RestockReminder;
use App\Models\SmsAiCall;
use App\Models\SmsDeclineReason;
use App\Models\SmsMessage;
use App\Models\SmsReply;
use App\Models\User;
use App\Support\SmsNoOrderReason;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Presentation Board → what texting and the AI agent contributed to a month's CRA sales, kept as a snapshot per month
 * (presentation-board:refresh-texting) because it reads the month's orders, texts and replies. Three nested figures,
 * never added up: ordered within 7 days of our text (the first CRA order after each text, before the next one; canceled
 * left out) ⊃ confirmed from a text (Orders Confirmed, SmsOrdersFromTexts) ⊃ the AI read a reply between the text and
 * the order. Only orders the CRAs sold count (ConversionBreakdown::craOrders), as in the board's gross sales, so each is
 * a true share of it. The small figures (summary) load with the page; the rows behind them (details) on the first click.
 */
class PresentationBoardTexting
{
    /** The first month shown: texting at scale and the AI agent both started in it. */
    public const FIRST_MONTH = '2026-12';

    private const CACHE_KEY = 'presentation-board.texting.';

    private const DETAILS_KEY = 'presentation-board.texting-details.';

    /** Days of a new month the month before is still taken again (late confirmations, returned orders). */
    private const SETTLE_DAYS = 8;

    /** Keys per whereIn, so a long month never builds one huge query. */
    private const CHUNK = 1000;

    /** A reply answered within this many seconds was the AI's quick answer. */
    private const QUICK_SECONDS = 60;

    private const REPLY_LABELS = [
        SmsReply::YES => 'Wants to reorder',
        SmsReply::STOP => 'Asked to stop',
        SmsReply::HAS_STOCK => 'Still has stock',
        SmsReply::LATER => 'Later',
        SmsReply::OTHER => 'Question or unclear',
        SmsReply::NOT_INTERESTED => 'Not interested',
        SmsReply::ORDERED => 'Already ordered',
        SmsReply::WRONG_NUMBER => 'Wrong number',
    ];

    private const COMPLAINT_YES = 'Complaint, read as a yes';

    public function __construct(private SmsOrdersFromTexts $fromTexts) {}

    /**
     * A month's figures (Y-m); null before FIRST_MONTH and until its first snapshot.
     *
     * @return array<string, mixed>|null
     */
    public function summary(string $month): ?array
    {
        return $month >= self::FIRST_MONTH ? Cache::get(self::CACHE_KEY.$month) : null;
    }

    /**
     * The rows behind a month's figures, as JSON.
     */
    public function details(string $month): ?string
    {
        $saved = Cache::get(self::DETAILS_KEY.$month);

        return $saved === null ? null : (string) gzuncompress(base64_decode($saved));
    }

    /**
     * Take this month's snapshot again, and last month's while it settles.
     */
    public function refresh(): void
    {
        $now = CarbonImmutable::now(config('segmentation.timezone'));
        $months = $now->day <= self::SETTLE_DAYS ? [$now->startOfMonth()->subMonth(), $now->startOfMonth()] : [$now->startOfMonth()];

        foreach ($months as $month) {
            $key = $month->format('Y-m');
            if ($key < self::FIRST_MONTH) {
                continue;
            }
            ['summary' => $summary, 'details' => $details] = $this->build($month, $now);
            // The backlog left is counted as of now: a month that is over keeps what it had at its end.
            if ($key !== $now->format('Y-m') && ($saved = $this->summary($key)) !== null) {
                $summary['backlog']['left'] = $saved['backlog']['left'];
                $details['left'] = json_decode((string) $this->details($key), true)['left'] ?? $details['left'];
            }
            // Compressed, then base64: the database cache holds text only.
            Cache::forever(self::DETAILS_KEY.$key, base64_encode(gzcompress((string) json_encode($details, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 6)));
            Cache::forever(self::CACHE_KEY.$key, $summary);
        }
    }

    /**
     * $month's figures up to $now.
     *
     * @return array{summary: array<string, mixed>, details: array<string, mixed>}
     */
    public function build(CarbonImmutable $month, CarbonImmutable $now): array
    {
        $tz = config('segmentation.timezone');
        $from = CarbonImmutable::parse($month->format('Y-m-01'), $tz);
        $until = $from->endOfMonth()->min($now->timezone($tz));
        $range = [$from->utc(), $until->utc()];
        $cras = User::get(['id', 'name', 'display_name', 'shift_start', 'shift_end'])->keyBy('id');

        $texts = $this->texts($range, $cras);
        $replies = $this->replies($range, $cras);
        $orders = $this->orders($from, $until, $replies, $cras);
        $backlog = $this->backlog($range, $cras);

        $days = [];
        for ($day = $from; $day->lte($until); $day = $day->addDay()) {
            $key = $day->toDateString();
            $placed = $orders->where('day', $key);
            $days[] = ['day' => $day->format('M j'), 'restock' => $texts['days'][$key]['restock'] ?? 0, 'follow_ups' => $texts['days'][$key]['follow_ups'] ?? 0,
                'replied' => $replies->where('day', $key)->unique('phone')->count(), 'orders' => $placed->count(), 'sales' => (float) $placed->sum('amount')];
        }

        $confirmed = $orders->where('confirmed', true);
        $helped = $orders->where('ai', true)->values();
        $read = $replies->where('ai', true);
        $quick = $read->where('quick', true);
        $wants = $replies->where('label', self::REPLY_LABELS[SmsReply::YES]);
        $reasons = $this->reasons($replies);
        $calls = $this->calls($range);
        $figure = fn (Collection $rows) => ['orders' => $rows->count(), 'sales' => (float) $rows->sum('amount')];
        $followUps = $orders->where('follow_up', true);

        $summary = [
            'built_at' => now()->toIso8601String(),
            'from' => $from->toDateString(),
            'to' => $until->toDateString(),
            'after' => $figure($orders),
            'confirmed' => $figure($confirmed),
            'ai' => $figure($helped),
            'follow_up_orders' => ['confirmed' => $followUps->where('confirmed', true)->count(), 'all' => $followUps->count()],
            'texts' => ['sent' => $texts['sent'], 'follow_ups' => $texts['follow_ups'], 'customers' => $texts['customers'], 'listed' => $texts['listed'], 'waiting' => $texts['waiting']],
            'replied' => ['customers' => $replies->unique('phone')->count(), 'yes' => $wants->unique('phone')->count(),
                'stop' => $replies->where('kind', SmsReply::STOP)->unique('phone')->count()],
            'backlog' => ['reached' => $backlog['reached'], 'texted' => $backlog['texted'], 'left' => $backlog['left'], 'reordered' => count($backlog['rows'])],
            'days' => $days,
            'reasons' => $reasons->groupBy('reason')->map(fn (Collection $rows, string $reason) => ['label' => SmsNoOrderReason::LABELS[$reason],
                'on' => $rows->where('stop', false)->count(), 'out' => $rows->where('stop', true)->count(), 'gave' => ! in_array($reason, [SmsNoOrderReason::OPTED_OUT, SmsNoOrderReason::SAID_NO], true)])
                // Those who gave a reason first, the biggest on top.
                ->sortBy([['gave', 'desc'], fn (array $a, array $b) => $b['on'] + $b['out'] <=> $a['on'] + $a['out']])->values()->all(),
            'agent' => [
                'since' => $read->min('read_on'),
                'wanted' => $wants->where('ai', true)->unique('phone')->count(),
                'full' => $figure($helped->where('full', true)),
                'read' => $read->count(),
                'read_customers' => $read->unique('phone')->count(),
                'quick' => $quick->count(),
                'quick_stops' => $quick->where('kind', SmsReply::STOP)->count(),
                'late' => $quick->where('late', true)->count(),
                'cost' => round((float) array_sum(array_column($calls, 2)), 4),
            ],
        ];

        $row = fn (array $item) => ['n' => $item['name'], 'p' => substr($item['phone'], -4), 'cra' => $item['cra']];

        return ['summary' => $summary, 'details' => [
            'after' => $orders->sortByDesc('at')->map(fn (array $order) => [...$row($order), 'what' => $order['what'], 'sent' => $order['sent'], 'ord' => $order['at']->format('M j, g:i A'),
                'items' => $order['items'], 'amt' => $order['amount'], 'st' => $order['status'], 'c' => $order['confirmed'], 'ai' => $order['ai'], 'back' => $order['returned']])->values(),
            'orders' => $this->chats($helped, $replies)->map(fn (array $order) => [...$row($order), 'full' => $order['full'], 'ord' => $order['at']->format('M j, g:i A'),
                'items' => $order['items'], 'amt' => $order['amount'], 'st' => $order['status'], 'chat' => $order['chat']])->values(),
            'replies' => $replies->map(fn (array $reply) => [...$row($reply), 'id' => $reply['customer'], 'at' => $reply['at']->format('M j, g:i A'), 'k' => $reply['label'], 'b' => self::shown($reply['body']),
                'ai' => $reply['ai'], 'q' => $reply['quick'], 'late' => $reply['late']])->values(),
            'why' => $reasons->map(fn (array $reply) => [...$row($reply), 'at' => $reply['at']->format('M j, g:i A'), 'b' => self::shown($reply['body']), 'k' => SmsNoOrderReason::LABELS[$reply['reason']], 'stop' => $reply['stop']])->values(),
            'steps' => $this->steps($texts['steps'], $replies, $orders, $until),
            'cras' => $this->perCra($texts['cras'], $replies, $orders),
            'backlog' => $backlog['rows'],
            'reach' => $backlog['cras'],
            'left' => $backlog['when'],
            'cost' => $calls,
        ]];
    }

    /**
     * The texts sent in the range (restock texts and follow-ups that went out), and the customers on its text lists,
     * texted or not. waiting = on a list, not texted yet and still to go.
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $range
     * @param  Collection<int, User>  $cras
     * @return array<string, mixed>
     */
    private function texts(array $range, Collection $cras): array
    {
        $tz = config('segmentation.timezone');
        $sent = fn () => RestockReminder::where('status', RestockReminder::SENT)->whereBetween('sent_at', $range);
        $customers = $days = $steps = $perCra = [];
        $followUps = $count = 0;
        // Orders count for 7 days: only texts older than that say how many ordered.
        $settled = $range[1]->subDays(SmsOrdersFromTexts::DAYS);

        $sent()->select(['id', 'user_id', 'phone_key', 'kind', 'follow_up_number', 'sent_at'])->toBase()->orderBy('id')
            ->chunkById(5000, function (Collection $rows) use (&$customers, &$days, &$steps, &$perCra, &$followUps, &$count, $settled, $cras, $tz) {
                foreach ($rows as $text) {
                    $at = CarbonImmutable::parse($text->sent_at, 'UTC');
                    $isFollowUp = $text->kind === RestockReminder::FOLLOW_UP;
                    $what = self::what($isFollowUp, (int) $text->follow_up_number);
                    $day = $at->timezone($tz)->toDateString();
                    $cra = $cras->get($text->user_id)?->displayName() ?? 'No CRA';
                    $customers[$text->phone_key] = true;
                    $days[$day][$isFollowUp ? 'follow_ups' : 'restock'] = ($days[$day][$isFollowUp ? 'follow_ups' : 'restock'] ?? 0) + 1;
                    $steps[$what]['sent'] = ($steps[$what]['sent'] ?? 0) + 1;
                    $steps[$what]['settled'] = ($steps[$what]['settled'] ?? 0) + ($at->lt($settled) ? 1 : 0);
                    $perCra[$cra]['sent'] = ($perCra[$cra]['sent'] ?? 0) + 1;
                    $perCra[$cra]['follow_ups'] = ($perCra[$cra]['follow_ups'] ?? 0) + ($isFollowUp ? 1 : 0);
                    $followUps += $isFollowUp ? 1 : 0;
                    $count++;
                }
            });

        $texted = $sent()->select('phone_key');

        return ['sent' => $count, 'follow_ups' => $followUps, 'customers' => count($customers), 'days' => $days, 'steps' => $steps, 'cras' => $perCra,
            'listed' => RestockReminder::where(fn ($query) => $query->whereBetween('created_at', $range)
                ->orWhere(fn ($q) => $q->where('status', RestockReminder::SENT)->whereBetween('sent_at', $range)))->distinct()->count('phone_key'),
            'waiting' => RestockReminder::whereIn('status', [RestockReminder::PENDING, RestockReminder::QUEUED])->whereBetween('created_at', $range)
                ->whereNotIn('phone_key', $texted)->distinct()->count('phone_key'),
        ];
    }

    /**
     * The replies to our texts in the range, newest first. ai = the AI agent read it; quick = the AI answered within a
     * minute; late = outside the CRA's shift. reason = why they didn't reorder (SmsNoOrderReason).
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $range
     * @param  Collection<int, User>  $cras
     * @return Collection<int, array<string, mixed>>
     */
    private function replies(array $range, Collection $cras): Collection
    {
        $tz = config('segmentation.timezone');
        $saved = SmsReply::with('reminder:id,customer_name')->whereNotNull('restock_reminder_id')->whereBetween('received_at', $range)
            ->orderByDesc('received_at')->orderByDesc('id')
            ->get(['id', 'user_id', 'restock_reminder_id', 'phone_key', 'body', 'kind', 'received_at', 'ai_read_at', 'no_order_reason']);
        $aiReasons = collect();
        foreach ($saved->pluck('id')->chunk(self::CHUNK) as $ids) {
            $aiReasons = $aiReasons->union(SmsDeclineReason::whereIn('sms_reply_id', $ids->all())->orderBy('id')->pluck('category', 'sms_reply_id'));
        }
        $answers = $this->aiTexts($saved->whereNotNull('ai_read_at')->pluck('phone_key')->unique()->values(), $range[0], $range[1]->addMinutes(2));
        $customers = $saved->pluck('phone_key')->unique()->values()->flip();

        return $saved->map(function (SmsReply $reply) use ($cras, $aiReasons, $answers, $customers, $tz) {
            $at = CarbonImmutable::parse($reply->received_at)->timezone($tz);
            $cra = $cras->get($reply->user_id);
            $reason = SmsNoOrderReason::of($reply->kind, (string) $reply->body, $reply->no_order_reason, $aiReasons[$reply->id] ?? null);
            $isRead = $reply->ai_read_at !== null;

            return [
                'phone' => (string) $reply->phone_key,
                'customer' => $customers[$reply->phone_key],
                'text_id' => $reply->restock_reminder_id,
                'name' => self::shortName((string) $reply->reminder?->customer_name),
                'cra' => $cra?->displayName() ?? 'No CRA',
                'at' => $at,
                'day' => $at->toDateString(),
                'kind' => $reply->kind,
                'label' => $reply->kind === SmsReply::YES && in_array($reason, SmsNoOrderReason::COMPLAINTS, true) ? self::COMPLAINT_YES : (self::REPLY_LABELS[$reply->kind] ?? $reply->kind),
                'body' => (string) $reply->body,
                'reason' => $reason,
                'ai' => $isRead,
                'read_on' => $isRead ? CarbonImmutable::parse($reply->ai_read_at)->timezone($tz)->toDateString() : null,
                'quick' => $isRead && collect($answers[$reply->phone_key] ?? [])->contains(fn (array $answer) => $answer['at']->gte($at) && $answer['at']->lte($at->addSeconds(self::QUICK_SECONDS))),
                'late' => (bool) ($cra?->shift_start && $cra->shift_end && ($at->format('H:i') < substr($cra->shift_start, 0, 5) || $at->format('H:i') >= substr($cra->shift_end, 0, 5))),
            ];
        });
    }

    /**
     * The CRAs' orders of the range that came within 7 days of our text: the first after each text, under the last text
     * sent before it, and every confirmed one.
     *
     * @param  Collection<int, array<string, mixed>>  $replies
     * @param  Collection<int, User>  $cras
     * @return Collection<int, array<string, mixed>>
     */
    private function orders(CarbonImmutable $from, CarbonImmutable $until, Collection $replies, Collection $cras): Collection
    {
        $tz = config('segmentation.timezone');
        $accounts = ConversionBreakdown::accounts(LeadGenerator::crasBetween($from->startOfDay(), $until->startOfDay()));
        if ($accounts->isEmpty()) {
            return collect();
        }

        $sold = ConversionBreakdown::craOrders($accounts, $from->startOfDay(), $until->startOfDay())
            ->where(fn ($query) => $query->whereNull('pancake_orders.status')->orWhere('pancake_orders.status', '!=', PancakeOrder::CANCELED))
            ->whereNotNull('pancake_orders.phone_key')->where('pancake_orders.ordered_at', '<=', $until->utc())
            ->orderBy('pancake_orders.ordered_at')->get();
        $texts = collect();
        foreach ($sold->pluck('phone_key')->unique()->chunk(self::CHUNK) as $phones) {
            $texts = $texts->concat(RestockReminder::where('status', RestockReminder::SENT)->whereIn('phone_key', $phones->all())
                ->whereBetween('sent_at', [$from->utc()->subDays(SmsOrdersFromTexts::DAYS), $until->utc()])
                ->orderBy('sent_at')->toBase()->get(['id', 'user_id', 'phone_key', 'customer_name', 'kind', 'follow_up_number', 'sent_at']));
        }
        $texts = $texts->groupBy('phone_key');
        $confirmed = $this->confirmed($from, $until);
        $readBy = $replies->where('ai', true)->groupBy('phone');

        $counted = [];

        return $sold->map(function (PancakeOrder $order) use ($texts, $confirmed, $readBy, $cras, $tz, &$counted) {
            $at = CarbonImmutable::parse($order->ordered_at);
            $text = ($texts[$order->phone_key] ?? collect())
                ->last(fn ($sent) => $at->gte(CarbonImmutable::parse($sent->sent_at, 'UTC')) && $at->lt(CarbonImmutable::parse($sent->sent_at, 'UTC')->addDays(SmsOrdersFromTexts::DAYS)));
            $source = $confirmed[(string) $order->pancake_order_id] ?? null;
            if (! $text || (isset($counted[$text->id]) && $source === null)) {
                return null;
            }
            $counted[$text->id] = true;
            $sentAt = CarbonImmutable::parse($text->sent_at, 'UTC')->timezone($tz);
            $isFollowUp = $text->kind === RestockReminder::FOLLOW_UP;

            return [
                'phone' => (string) $order->phone_key,
                'name' => self::shortName((string) ($text->customer_name ?: $order->customer_name)),
                'cra' => $cras->get($text->user_id)?->displayName() ?? 'No CRA',
                'what' => self::what($isFollowUp, (int) $text->follow_up_number),
                'follow_up' => $isFollowUp,
                'sent_at' => $sentAt,
                'sent' => $sentAt->format('M j'),
                'at' => $at->timezone($tz),
                'day' => $at->timezone($tz)->toDateString(),
                'items' => collect($order->items ?? [])->map(fn (array $item) => trim((string) ($item['variation_info']['name'] ?? $item['name'] ?? 'Product')))->unique()->join(', '),
                'amount' => $order->sales(),
                'status' => self::statusLabel($order->status_name),
                'returned' => str_starts_with((string) $order->status_name, 'return'),
                'confirmed' => $source !== null,
                'ai' => $source !== null && ($readBy[$order->phone_key] ?? collect())->contains(fn (array $reply) => $reply['at']->gte($sentAt) && $reply['at']->lte($at)),
                'full' => $source === 'ai',
            ];
        })->filter()->values();
    }

    /**
     * The Orders Confirmed orders of the range, canceled left out: order id => source. A week at a time, so a busy
     * month's texts are never all in memory at once.
     *
     * @return array<string, string>
     */
    private function confirmed(CarbonImmutable $from, CarbonImmutable $until): array
    {
        $found = [];
        for ($start = $from->startOfDay(); $start->lte($until); $start = $start->addWeek()) {
            foreach ($this->fromTexts->between(null, $start, $start->addDays(6)->min($until->startOfDay())) as $order) {
                if (! $order['canceled'] && $order['ordered_at']->lte($until)) {
                    $found[$order['order_id']] = $order['source'];
                }
            }
        }

        return $found;
    }

    /**
     * One reply per customer who answered and didn't reorder afterwards, with why. stop = they opted out.
     *
     * @param  Collection<int, array<string, mixed>>  $replies
     * @return Collection<int, array<string, mixed>>
     */
    private function reasons(Collection $replies): Collection
    {
        $byCustomer = $replies->reverse()->groupBy('phone')->map(fn (Collection $rows) => $rows->values());
        $orderedAt = [];
        foreach ($byCustomer->keys()->chunk(self::CHUNK) as $phones) {
            PancakeOrder::whereIn('phone_key', $phones->map(fn ($phone) => (string) $phone)->all())->where('ordered_at', '>=', $replies->last()['at']->utc())
                ->where(fn ($query) => $query->whereNull('status')->orWhereNotIn('status', [PancakeOrder::CANCELED, CraPerformance::DELETED]))
                ->toBase()->get(['phone_key', 'ordered_at'])
                ->each(function ($order) use (&$orderedAt) {
                    $orderedAt[$order->phone_key] = max($orderedAt[$order->phone_key] ?? '', (string) $order->ordered_at);
                });
        }

        return $byCustomer->map(function (Collection $rows, $phone) use ($orderedAt) {
            if (isset($orderedAt[$phone]) && CarbonImmutable::parse($orderedAt[$phone], 'UTC')->gt($rows->last()['at'])) {
                return null;
            }
            $shows = SmsNoOrderReason::ofCustomer($rows->pluck('reason')->all());
            if ($shows === null) {
                return null;
            }
            $reason = $rows[$shows]['reason'];
            // Their fullest message with that reason, not a bare STOP.
            $said = $rows->where('reason', $reason)->sortByDesc(fn (array $reply) => preg_match('/^\W*stop\W*$/i', $reply['body']) ? 0 : mb_strlen($reply['body']))->first();

            return [...$said, 'stop' => $rows->contains('kind', SmsReply::STOP)];
        })->filter()->sortByDesc('at')->values();
    }

    /**
     * Older customers handed to CRAs in the range who were then handled (texted, called or marked), who of them
     * reordered, and the ones still never touched, by when their supply ran out. Customers, not leads.
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $range
     * @param  Collection<int, User>  $cras
     * @return array{reached: int, texted: int, left: int, rows: list<array<string, mixed>>, cras: list<array{0: string, 1: int, 2: int}>, when: list<array{0: string, 1: int}>}
     */
    private function backlog(array $range, Collection $cras): array
    {
        $tz = config('segmentation.timezone');
        $reached = $reordered = [];
        $handed = BacklogHandout::whereBetween('created_at', $range)->selectRaw('lead_id, min(created_at) as handed_at')->groupBy('lead_id')->toBase()->pluck('handed_at', 'lead_id');
        foreach ($handed->chunk(self::CHUNK) as $chunk) {
            Lead::processed()->whereIn('id', $chunk->keys()->all())->toBase()
                ->get(['id', 'phone_number', 'customer_name', 'product_name', 'assigned_to', 'repeat_purchase', 'repeat_purchase_on', 'est_out_of_stock_date'])
                ->each(function ($lead) use (&$reached, &$reordered, $handed, $tz) {
                    $phone = LeadGenerator::normalizePhone((string) $lead->phone_number);
                    $reached[$phone] ??= (int) $lead->assigned_to;
                    $handedOn = CarbonImmutable::parse($handed[$lead->id], 'UTC')->timezone($tz)->toDateString();
                    if ($lead->repeat_purchase === 'yes' && $lead->repeat_purchase_on !== null && substr((string) $lead->repeat_purchase_on, 0, 10) >= $handedOn) {
                        $reordered[$phone] ??= $lead;
                    }
                });
        }

        $texted = 0;
        foreach (array_chunk(array_map('strval', array_keys($reached)), self::CHUNK) as $phones) {
            $texted += RestockReminder::where('status', RestockReminder::SENT)->whereIn('phone_key', $phones)->distinct()->count('phone_key');
        }

        $left = [];
        Lead::untouched()->where('order_id', 'not like', Lead::POS_PREFIX.'%')->where('listed_on', '<', WorkingDate::leadDayFor($range[1]->timezone($tz)->startOfDay())->toDateString())
            ->select(['id', 'phone_number', 'est_out_of_stock_date'])->toBase()->orderBy('id')
            ->chunkById(5000, function (Collection $leads) use (&$left, $reached) {
                foreach ($leads as $lead) {
                    $phone = LeadGenerator::normalizePhone((string) $lead->phone_number);
                    if ($phone !== '' && ! isset($reached[$phone])) {
                        // Year and quarter as a number: 96,000 customers stay small in memory.
                        $ranOut = (int) substr((string) $lead->est_out_of_stock_date, 0, 4) * 10 + intdiv((int) substr((string) $lead->est_out_of_stock_date, 5, 2) + 2, 3);
                        $left[$phone] = max($left[$phone] ?? 0, $ranOut);
                    }
                }
            });
        $year = $range[1]->timezone($tz)->year;
        $when = [];
        foreach ($left as $ranOut) {
            $bucket = intdiv($ranOut, 10) === $year ? $ranOut : intdiv($ranOut, 10) * 10;
            $when[$bucket] = ($when[$bucket] ?? 0) + 1;
        }
        krsort($when);
        $quarters = [1 => 'Jan – Mar', 'Apr – Jun', 'Jul – Sep', 'Oct – Dec'];

        $name = fn ($id) => $cras->get($id)?->displayName() ?? 'No CRA';
        $rows = collect($reordered)->map(fn ($lead, $phone) => ['n' => self::shortName((string) $lead->customer_name), 'p' => substr((string) $phone, -4), 'cra' => $name($lead->assigned_to), 'prod' => (string) $lead->product_name,
            'est' => CarbonImmutable::parse($lead->est_out_of_stock_date)->format('M j'), 'on' => CarbonImmutable::parse($lead->repeat_purchase_on)->format('M j'), 'day' => substr((string) $lead->repeat_purchase_on, 0, 10)])
            ->sortByDesc('day')->map(fn (array $row) => array_diff_key($row, ['day' => 0]))->values();

        return ['reached' => count($reached), 'texted' => $texted, 'left' => count($left), 'rows' => $rows->all(),
            'cras' => collect($reached)->countBy(fn (int $id) => $name($id))->map(fn (int $count, string $cra) => [$cra, $count, $rows->where('cra', $cra)->count()])->sortByDesc(1)->values()->all(),
            'when' => collect($when)->map(fn (int $count, int $bucket) => [($bucket % 10 ? $quarters[$bucket % 10].' ' : '').intdiv($bucket, 10), $count])->values()->all(),
        ];
    }

    /**
     * The conversation behind each order the AI helped with, from our text to the order, oldest first.
     *
     * @param  Collection<int, array<string, mixed>>  $orders
     * @param  Collection<int, array<string, mixed>>  $replies
     * @return Collection<int, array<string, mixed>>
     */
    private function chats(Collection $orders, Collection $replies): Collection
    {
        if ($orders->isEmpty()) {
            return collect();
        }
        $answers = $this->aiTexts($orders->pluck('phone')->unique()->values(), $orders->min('sent_at')->utc(), $orders->max('at')->utc());
        $said = $replies->reverse()->groupBy('phone');

        return $orders->sortByDesc('at')->map(function (array $order) use ($answers, $said) {
            $between = fn (array $message) => $message['at']->gte($order['sent_at']) && $message['at']->lte($order['at']);
            $chat = collect($said[$order['phone']] ?? [])->filter($between)->map(fn (array $reply) => ['at' => $reply['at'], 'who' => 'c', 'body' => $reply['body']])
                ->concat(collect($answers[$order['phone']] ?? [])->filter($between)->map(fn (array $answer) => ['at' => $answer['at'], 'who' => 'a', 'body' => $answer['body']]))
                ->sortBy(fn (array $message) => $message['at']->getTimestamp() * 2 + ($message['who'] === 'a' ? 1 : 0));

            return [...$order, 'chat' => $chat->map(fn (array $message) => [$message['at']->format('M j, g:i A'), $message['who'], self::shown($message['body'])])->values()->all()];
        });
    }

    /**
     * The AI's texts to these customers, oldest first.
     *
     * @param  Collection<int, string>  $phones
     * @return array<string, list<array{at: CarbonImmutable, body: string}>>
     */
    private function aiTexts(Collection $phones, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $tz = config('segmentation.timezone');
        $found = [];
        foreach ($phones->chunk(self::CHUNK) as $chunk) {
            SmsMessage::join('restock_reminders', 'restock_reminders.id', '=', 'sms_messages.restock_reminder_id')
                ->where('sms_messages.is_ai', true)->whereIn('restock_reminders.phone_key', $chunk->all())->whereBetween('sms_messages.sent_at', [$from, $to])
                ->orderBy('sms_messages.sent_at')->orderBy('sms_messages.id')->toBase()->get(['restock_reminders.phone_key', 'sms_messages.sent_at', 'sms_messages.body'])
                ->each(function ($message) use (&$found, $tz) {
                    $found[$message->phone_key][] = ['at' => CarbonImmutable::parse($message->sent_at, 'UTC')->timezone($tz), 'body' => (string) $message->body];
                });
        }

        return $found;
    }

    /**
     * Each kind of text: sent, how many got a reply, the orders after it, and the order rate of texts whose 7 days are over.
     *
     * @param  array<string, array{sent: int, settled: int}>  $steps
     * @return list<array<string, mixed>>
     */
    private function steps(array $steps, Collection $replies, Collection $orders, CarbonImmutable $until): array
    {
        $replied = [];
        foreach ($replies->pluck('text_id')->unique()->chunk(self::CHUNK) as $ids) {
            foreach (RestockReminder::whereIn('id', $ids->all())->where('sent_at', '>=', $until->startOfMonth()->utc())->toBase()->get(['kind', 'follow_up_number']) as $text) {
                $what = self::what($text->kind === RestockReminder::FOLLOW_UP, (int) $text->follow_up_number);
                $replied[$what] = ($replied[$what] ?? 0) + 1;
            }
        }
        // "Restock text" first, then the follow-ups in order.
        uksort($steps, fn (string $a, string $b) => ($b === 'Restock text') <=> ($a === 'Restock text') ?: strnatcmp($a, $b));
        $settled = $until->subDays(SmsOrdersFromTexts::DAYS);

        return collect($steps)->map(function (array $step, string $what) use ($orders, $replied, $settled, $until) {
            $mine = $orders->where('what', $what);

            return ['what' => $what, 'sent' => $step['sent'], 'replied' => $replied[$what] ?? 0, 'orders' => $mine->count(), 'confirmed' => $mine->where('confirmed', true)->count(),
                'sales' => (float) $mine->sum('amount'), 'settled' => $step['settled'],
                'settled_orders' => $mine->filter(fn (array $order) => $order['sent_at']->gte($until->startOfMonth()) && $order['sent_at']->lt($settled))->count()];
        })->values()->all();
    }

    /**
     * @param  array<string, array{sent: int, follow_ups: int}>  $texts
     * @return list<array<string, mixed>>
     */
    private function perCra(array $texts, Collection $replies, Collection $orders): array
    {
        return collect($texts)->map(fn (array $sent, string $cra) => ['cra' => $cra, 'sent' => $sent['sent'], 'follow_ups' => $sent['follow_ups'],
            'replied' => $replies->where('cra', $cra)->unique('phone')->count(), 'orders' => $orders->where('cra', $cra)->count(), 'sales' => (float) $orders->where('cra', $cra)->sum('amount')])
            ->sortByDesc('sent')->values()->all();
    }

    /**
     * The AI's calls to Claude per day: [day, calls, dollars]; the Simulation's left out.
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $range
     * @return list<array{0: string, 1: int, 2: float}>
     */
    private function calls(array $range): array
    {
        return SmsAiCall::where('simulated', false)->whereBetween('created_at', $range)->orderBy('created_at')->toBase()->get(['cost_usd', 'created_at'])
            ->groupBy(fn ($call) => CarbonImmutable::parse($call->created_at, 'UTC')->timezone(config('segmentation.timezone'))->toDateString())
            ->map(fn (Collection $rows, string $day) => [CarbonImmutable::parse($day)->format('M j'), $rows->count(), round((float) $rows->sum('cost_usd'), 6)])->values()->all();
    }

    private static function what(bool $isFollowUp, int $number): string
    {
        return $isFollowUp ? 'Follow-up '.max(1, $number) : 'Restock text';
    }

    /** Pancake's status as people say it ("waitting" is Pancake's spelling). */
    private static function statusLabel(?string $status): string
    {
        return $status === 'waitting' ? 'Waiting' : ucfirst(str_replace('_', ' ', (string) ($status ?: 'new')));
    }

    /** "Norly B.": enough to know the customer when the board is presented. */
    private static function shortName(string $name): string
    {
        $words = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return 'No name';
        }

        return mb_convert_case($words[0], MB_CASE_TITLE).(count($words) > 1 ? ' '.mb_strtoupper(mb_substr(end($words), 0, 1)).'.' : '');
    }

    /** A message as the board shows it: no address or phone number, since it is presented to others. */
    private static function shown(string $body): string
    {
        if (preg_match('/address:|final order|\b(purok|brgy|barangay|sitio|blk|zip ?code)\b/iu', $body)) {
            return '(Message with their name and address)';
        }

        return trim((string) preg_replace('/\+?\d[\d\s-]{8,}\d/', '(number)', $body));
    }
}
