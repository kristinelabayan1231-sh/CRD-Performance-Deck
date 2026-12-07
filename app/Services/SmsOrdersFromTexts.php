<?php

namespace App\Services;

use App\Models\CvrOrderEntry;
use App\Models\OrderDraft;
use App\Models\PancakeEngagement;
use App\Models\PancakeOrder;
use App\Models\RestockReminder;
use App\Models\SmsAiFlow;
use App\Models\SmsReply;
use App\Models\User;
use App\Support\PancakeAccounts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Orders Confirmed: the Pancake orders customers made within DAYS days after one of our texts (restock text or
 * follow-up), so we know how many orders came from the SMS. Only orders the texting CRA made herself count: sold from her
 * own Pancake account, or put on her in the CVR Tracker; another CRA's or a buddy account's order after her text doesn't. Each is marked AI-assisted (the AI's confirmed draft became
 * the order), Replied YES (they said yes before ordering) or Texted (any reply they gave is shown). Canceled orders stay
 * in, marked; deleted ones are left out. The amount is the sale as Shecom counts it (PancakeOrder::sales()).
 */
class SmsOrdersFromTexts
{
    /** Days after our text an order still counts as from the text. */
    public const DAYS = 7;

    /** Keys per whereIn, so a long month never builds one huge query. */
    private const CHUNK = 1000;

    /** Where the customer came from => label. */
    public const SOURCES = ['ai' => 'AI-assisted', 'reply' => 'Replied YES', 'texted' => 'Texted'];

    /**
     * The orders from our texts made between $from and $to (Manila days), for $craId (null = every CRA), newest first
     * unless $oldestFirst.
     *
     * @return Collection<int, array{order_id: string, phone_key: string, name: string, number: string, source: string, cra: ?string, texted_at: CarbonImmutable, text_label: string, replied_at: ?CarbonImmutable, reply: ?string, ordered_at: CarbonImmutable, items: string, tsd: bool, amount: float, canceled: bool, status: ?string, made_here: bool}>
     */
    public function between(?int $craId, CarbonImmutable $from, CarbonImmutable $to, bool $oldestFirst = false): Collection
    {
        $tz = config('segmentation.timezone');
        $fromUtc = $from->timezone($tz)->startOfDay()->utc();
        $toUtc = $to->timezone($tz)->endOfDay()->utc();

        $texts = RestockReminder::where('status', RestockReminder::SENT)->whereNotNull('sent_at')
            ->whereBetween('sent_at', [$fromUtc->subDays(self::DAYS), $toUtc])
            ->when($craId, fn ($q) => $q->where('user_id', $craId))
            ->get(['id', 'phone_key', 'phone_number', 'customer_name', 'user_id', 'sent_at', 'kind', 'follow_up_number'])
            ->groupBy('phone_key');
        if ($texts->isEmpty()) {
            return collect();
        }

        $orders = collect();
        $replies = collect();
        foreach ($texts->keys()->chunk(self::CHUNK) as $keys) {
            $orders = $orders->concat(PancakeOrder::whereIn('phone_key', $keys->all())->whereBetween('ordered_at', [$fromUtc, $toUtc])
                ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 7))
                ->get(['pancake_order_id', 'phone_key', 'customer_name', 'phone_number', 'ordered_at', 'status', 'status_name', 'items', 'tsd_upsell', 'shecom_sales', 'items_total', 'total_price', 'total_discount', 'seller_name']));
            $replies = $replies->concat(SmsReply::whereIn('phone_key', $keys->all())->whereBetween('received_at', [$fromUtc->subDays(self::DAYS), $toUtc])
                ->get(['phone_key', 'body', 'kind', 'received_at']));
        }
        $replies = $replies->groupBy('phone_key');
        $drafts = OrderDraft::whereIn('pancake_order_id', $orders->pluck('pancake_order_id')->filter()->all())->get(['pancake_order_id', 'is_ai'])->keyBy('pancake_order_id');
        $confirmed = SmsAiFlow::whereIn('phone_key', $orders->pluck('phone_key')->unique()->all())->where('stage', SmsAiFlow::CONFIRMED)
            ->get(['phone_key', 'updated_at'])->groupBy('phone_key');
        $cras = User::whereIn('id', $texts->flatten()->pluck('user_id')->filter()->unique()->all())->get(['id', 'name', 'display_name'])->keyBy('id');
        $madeBy = $this->madeBy($orders);

        $rows = $orders->map(function (PancakeOrder $order) use ($texts, $replies, $drafts, $confirmed, $cras, $madeBy, $tz) {
            $at = CarbonImmutable::parse($order->ordered_at);
            $text = $texts[$order->phone_key]->filter(fn (RestockReminder $sent) => $sent->sent_at->lte($at) && $sent->sent_at->gte($at->subDays(self::DAYS)))
                ->sortByDesc('sent_at')->first();
            // Only the texting CRA's own sale counts.
            if (! $text || ($madeBy[$order->pancake_order_id] ?? null) !== $text->user_id) {
                return null;
            }

            $after = ($replies[$order->phone_key] ?? collect())->filter(fn (SmsReply $reply) => $reply->received_at->gte($text->sent_at) && $reply->received_at->lte($at))->sortByDesc('received_at');
            $yes = $after->firstWhere('kind', SmsReply::YES);
            $aiConfirmed = ($confirmed[$order->phone_key] ?? collect())->first(fn (SmsAiFlow $flow) => $flow->updated_at->gte($text->sent_at) && $flow->updated_at->lte($at));
            $draft = $drafts[$order->pancake_order_id] ?? null;
            $source = ($draft?->is_ai || $aiConfirmed) ? 'ai' : ($yes ? 'reply' : 'texted');
            $reply = $source === 'texted' ? $after->first() : $yes;

            return [
                'order_id' => (string) $order->pancake_order_id,
                'phone_key' => $order->phone_key,
                'name' => (string) ($order->customer_name ?: $text->customer_name),
                'number' => (string) ($order->phone_number ?: $text->phone_number),
                'source' => $source,
                'cra' => $cras[$text->user_id]?->displayName(),
                'texted_at' => CarbonImmutable::parse($text->sent_at)->timezone($tz),
                'text_label' => $text->isFollowUp() ? 'Follow-up '.max(1, (int) $text->follow_up_number) : 'Restock text',
                'replied_at' => $source === 'ai' && $aiConfirmed ? CarbonImmutable::parse($aiConfirmed->updated_at)->timezone($tz) : ($reply ? CarbonImmutable::parse($reply->received_at)->timezone($tz) : null),
                'reply' => $source === 'ai' ? 'Confirmed by text' : $reply?->body,
                'ordered_at' => $at->timezone($tz),
                'items' => collect($order->items ?? [])->map(fn (array $item) => ((int) ($item['quantity'] ?? 1)).'x '.trim((string) ($item['variation_info']['name'] ?? $item['name'] ?? 'Product')))->join(', '),
                'tsd' => (bool) $order->tsd_upsell,
                'amount' => $order->sales(),
                'canceled' => $order->status === PancakeOrder::CANCELED,
                'status' => $order->status_name,
                'made_here' => $draft !== null,
            ];
        })->filter()->values();

        return $oldestFirst ? $rows->sortBy(fn (array $row) => $row['ordered_at']->getTimestamp())->values() : $rows->sortByDesc(fn (array $row) => $row['ordered_at']->getTimestamp())->values();
    }

    /**
     * This month's orders from texts for the tracker header's count, kept for 10 minutes.
     */
    public function monthCount(?int $craId): int
    {
        return (int) Cache::remember('orders_confirmed.month.'.($craId ?? 'all'), now()->addMinutes(10), function () use ($craId) {
            $today = CarbonImmutable::now(config('segmentation.timezone'));

            return $this->between($craId, $today->startOfMonth(), $today)->count();
        });
    }

    /**
     * The CRA who made each order: the one the CVR Tracker puts it on, else the owner of the Pancake account it was sold
     * from (her own and her other accounts, PancakeAccounts::keysOf); null for any other seller (a buddy account, FSD).
     *
     * @param  Collection<int, PancakeOrder>  $orders
     * @return array<string, int|null> order id => CRA id
     */
    private function madeBy(Collection $orders): array
    {
        if ($orders->isEmpty()) {
            return [];
        }

        $bySeller = PancakeAccounts::craBySeller(User::whereNotNull('pancake_name')->get(['id', 'pancake_name']))->map(fn (User $cra) => $cra->id);
        $assigned = CvrOrderEntry::whereIn('pancake_order_id', $orders->pluck('pancake_order_id')->all())->whereNotNull('user_id')->pluck('user_id', 'pancake_order_id');

        return $orders->mapWithKeys(fn (PancakeOrder $order) => [(string) $order->pancake_order_id => isset($assigned[$order->pancake_order_id])
            ? (int) $assigned[$order->pancake_order_id]
            : ($bySeller[PancakeEngagement::staffKey($order->seller_name)] ?? null)])->all();
    }
}
