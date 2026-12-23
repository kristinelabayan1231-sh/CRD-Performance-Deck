<?php

namespace App\Services;

use App\Models\CvrOrderEntry;
use App\Models\Lead;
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
 * follow-up), so we know how many orders came from the SMS. An order made on the website (Create order) counts; one made
 * in Pancake only when the customer said yes (a YES reply, or confirmed the AI's order) and the CRA marked them reordered
 * on the website (Mark reordered), so other orders made straight in Pancake don't mix in. A website order for a customer
 * who said yes to the text (a YES reply or the AI's order) counts up to WEBSITE_DAYS days after it, since the CRA can
 * only make it once they reach the customer; and only an order that is the texting CRA's (ownerOf: her exclusive POS tag on it or
 * her lead for the customer, whoever processed it), never one that is another CRA's. Each is AI-assisted or Replied YES. Canceled orders stay
 * in, marked; deleted ones are left out. The amount is the sale as Shecom counts it (PancakeOrder::sales()).
 */
class SmsOrdersFromTexts
{
    /** Days after our text an order still counts as from the text. */
    public const DAYS = 7;

    /** Days after our text a website order (Create order) still counts, when the customer said yes to the text. */
    public const WEBSITE_DAYS = 30;

    /** Keys per whereIn, so a long month never builds one huge query. */
    private const CHUNK = 1000;

    /** Where the customer came from => label. */
    public const SOURCES = ['ai' => 'AI-assisted', 'reply' => 'Replied YES', 'created' => 'Create order'];

    /**
     * The orders from our texts made between $from and $to (Manila days), for $craId (null = every CRA), newest first
     * unless $oldestFirst. With $withProducts each row also lists its products as the sales modules split them
     * (CraProductSales::split(): an add-on TSD processed left out).
     *
     * @return Collection<int, array{order_id: string, phone_key: string, name: string, number: string, source: string, cra_id: int, cra: ?string, texted_at: CarbonImmutable, text_label: string, replied_at: ?CarbonImmutable, reply: ?string, ordered_at: CarbonImmutable, items: string, tsd: bool, amount: float, canceled: bool, status: ?string, made_here: bool, products?: Collection<int, array{name: string, qty: int, sales: float}>}>
     */
    public function between(?int $craId, CarbonImmutable $from, CarbonImmutable $to, bool $oldestFirst = false, bool $withProducts = false): Collection
    {
        $tz = config('segmentation.timezone');
        $fromUtc = $from->timezone($tz)->startOfDay()->utc();
        $toUtc = $to->timezone($tz)->endOfDay()->utc();

        $texts = RestockReminder::where('status', RestockReminder::SENT)->whereNotNull('sent_at')
            ->whereBetween('sent_at', [$fromUtc->subDays(self::WEBSITE_DAYS), $toUtc])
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
                ->get(['pancake_order_id', 'phone_key', 'customer_name', 'phone_number', 'ordered_at', 'status', 'status_name', 'items', 'tsd_upsell', 'shecom_sales', 'shecom_tsd_sales', 'ordered_on', 'items_total', 'total_price', 'total_discount', 'seller_name', 'tags']));
            $replies = $replies->concat(SmsReply::whereIn('phone_key', $keys->all())->whereBetween('received_at', [$fromUtc->subDays(self::WEBSITE_DAYS), $toUtc])
                ->get(['phone_key', 'body', 'kind', 'received_at']));
        }
        $replies = $replies->groupBy('phone_key');
        $drafts = OrderDraft::whereIn('pancake_order_id', $orders->pluck('pancake_order_id')->filter()->all())->get(['pancake_order_id', 'is_ai'])->keyBy('pancake_order_id');
        $confirmed = SmsAiFlow::whereIn('phone_key', $orders->pluck('phone_key')->unique()->all())->where('stage', SmsAiFlow::CONFIRMED)
            ->get(['phone_key', 'updated_at'])->groupBy('phone_key');
        $cras = User::whereIn('id', $texts->flatten()->pluck('user_id')->filter()->unique()->all())->get(['id', 'name', 'display_name'])->keyBy('id');
        $madeBy = $this->ownerOf($orders);
        // When a CRA last marked each customer reordered on the website (Mark reordered, Create order).
        $marked = RestockReminder::whereIn('phone_key', $orders->pluck('phone_key')->unique()->values()->all())->whereNotNull('reordered_at')
            ->selectRaw('phone_key, max(reordered_at) as marked_at')->groupBy('phone_key')->pluck('marked_at', 'phone_key');

        $split = $withProducts ? app(CraProductSales::class) : null;
        $rows = $orders->map(function (PancakeOrder $order) use ($texts, $replies, $drafts, $confirmed, $cras, $madeBy, $marked, $tz, $split) {
            $at = CarbonImmutable::parse($order->ordered_at);
            $draft = $drafts[$order->pancake_order_id] ?? null;
            // A website order may come up to WEBSITE_DAYS after the text (checked for a yes below), others DAYS.
            $text = $texts[$order->phone_key]->filter(fn (RestockReminder $sent) => $sent->sent_at->lte($at) && $sent->sent_at->gte($at->subDays($draft ? self::WEBSITE_DAYS : self::DAYS)))
                ->sortByDesc('sent_at')->first();
            // Only an order that is the texting CRA's counts.
            if (! $text || ($madeBy[$order->pancake_order_id] ?? null) !== $text->user_id) {
                return null;
            }

            $after = ($replies[$order->phone_key] ?? collect())->filter(fn (SmsReply $reply) => $reply->received_at->gte($text->sent_at) && $reply->received_at->lte($at))->sortByDesc('received_at');
            $yes = $after->firstWhere('kind', SmsReply::YES);
            $aiConfirmed = ($confirmed[$order->phone_key] ?? collect())->first(fn (SmsAiFlow $flow) => $flow->updated_at->gte($text->sent_at) && $flow->updated_at->lte($at));
            // Past DAYS, only a website order for a customer who said yes to the text counts.
            if ($text->sent_at->lt($at->subDays(self::DAYS)) && ! $yes && ! $aiConfirmed) {
                return null;
            }
            $source = ($draft?->is_ai || $aiConfirmed) ? 'ai' : ($yes ? 'reply' : ($draft ? 'created' : null));
            $markedAfterText = isset($marked[$order->phone_key]) && CarbonImmutable::parse($marked[$order->phone_key])->gte($text->sent_at);
            // Made on the website (Create order); or made in Pancake for a customer who said yes and was marked reordered here.
            if ($source === null || ($draft === null && ! $markedAfterText)) {
                return null;
            }
            $reply = $yes;

            return [
                'order_id' => (string) $order->pancake_order_id,
                'phone_key' => $order->phone_key,
                'name' => (string) ($order->customer_name ?: $text->customer_name),
                'number' => (string) ($order->phone_number ?: $text->phone_number),
                'source' => $source,
                'cra_id' => (int) $text->user_id,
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
                ...($split ? ['products' => $split->split($order)->map(fn (array $item) => ['name' => $item['name'], 'qty' => $item['qty'], 'sales' => $item['sales']])] : []),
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
     * Whose each order is, whoever processed it: the CRA the CVR Tracker puts it on; else the CRA whose exclusive POS tag
     * it carries; else the CRA the customer's lead is assigned to; else the owner of the Pancake account it was sold from
     * (her own and her other accounts, PancakeAccounts::keysOf). Null when none (a buddy or FSD account's customer).
     *
     * @param  Collection<int, PancakeOrder>  $orders
     * @return array<string, int|null> order id => CRA id
     */
    private function ownerOf(Collection $orders): array
    {
        if ($orders->isEmpty()) {
            return [];
        }

        $cras = User::whereNotNull('pancake_name')->get(['id', 'pancake_name', 'exclusive_tag_id']);
        $bySeller = PancakeAccounts::craBySeller($cras)->map(fn (User $cra) => $cra->id);
        $byTag = $cras->filter(fn (User $cra) => (int) $cra->exclusive_tag_id > 0)->mapWithKeys(fn (User $cra) => [(int) $cra->exclusive_tag_id => $cra->id]);
        $assigned = CvrOrderEntry::whereIn('pancake_order_id', $orders->pluck('pancake_order_id')->all())->whereNotNull('user_id')->pluck('user_id', 'pancake_order_id');
        $leadCra = $this->leadCras($orders->pluck('phone_key')->filter()->unique()->values(), $cras->pluck('id'));

        return $orders->mapWithKeys(function (PancakeOrder $order) use ($bySeller, $byTag, $assigned, $leadCra) {
            $tagged = collect($order->tags ?? [])->map(fn ($tag) => $byTag[(int) $tag] ?? null)->filter()->first();

            return [(string) $order->pancake_order_id => match (true) {
                isset($assigned[$order->pancake_order_id]) => (int) $assigned[$order->pancake_order_id],
                $tagged !== null => (int) $tagged,
                isset($leadCra[$order->phone_key]) => $leadCra[$order->phone_key],
                default => $bySeller[PancakeEngagement::staffKey($order->seller_name)] ?? null,
            }];
        })->all();
    }

    /**
     * The CRA each customer's latest assigned lead is with (lead numbers are stored as entered: 9…, 09…, 639…, +639…).
     *
     * @param  Collection<int, string>  $phoneKeys
     * @param  Collection<int, int>  $craIds
     * @return array<string, int> phone key => CRA id
     */
    private function leadCras(Collection $phoneKeys, Collection $craIds): array
    {
        $found = [];
        foreach ($phoneKeys->chunk(self::CHUNK) as $keys) {
            $formats = $keys->flatMap(fn (string $key) => [$key, '0'.$key, '63'.$key, '+63'.$key])->values()->all();
            Lead::whereIn('phone_number', $formats)->whereIn('assigned_to', $craIds->all())->orderBy('listed_on')->orderBy('id')
                ->toBase()->get(['phone_number', 'assigned_to'])
                ->each(function ($lead) use (&$found) {
                    $found[LeadGenerator::normalizePhone((string) $lead->phone_number)] = (int) $lead->assigned_to;
                });
        }

        return $found;
    }
}
