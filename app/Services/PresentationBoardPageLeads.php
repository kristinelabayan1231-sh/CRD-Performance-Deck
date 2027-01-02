<?php

namespace App\Services;

use App\Models\ExclusiveListLead;
use App\Models\ExclusivePageLead;
use App\Models\PancakeEngagement;
use App\Models\PancakeOrder;
use App\Models\RestockReminder;
use App\Models\SmsReply;
use App\Models\User;
use App\Support\PancakeAccounts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Presentation Board → how far the leads from the unpublished pages (config exclusive_leads.page_leads.pages, split by
 * leads:import-page) have got: set aside for a CRA, put on her list, reached (texted or catered), replied, and bought
 * again, through a CRA or on their own; from_texts = orders confirmed from our texts (Orders Confirmed). Kept as a snapshot (presentation-board:refresh-texting) because it reads every
 * one of these leads; only plain arrays are cached.
 */
class PresentationBoardPageLeads
{
    private const CACHE_KEY = 'presentation-board.page-leads';

    /** Leads per pass, so tens of thousands are never held or queried at once. */
    private const CHUNK = 1000;

    /** Pancake's status for an order taken off (left out with canceled ones). */
    private const REMOVED = 7;

    /**
     * The last snapshot; null until the first one.
     *
     * @return array<string, mixed>|null
     */
    public function summary(): ?array
    {
        return Cache::get(self::CACHE_KEY);
    }

    /**
     * Take the snapshot again.
     */
    public function refresh(): void
    {
        Cache::forever(self::CACHE_KEY, $this->build());
    }

    /**
     * Every unpublished page's figures, and each CRA's across them.
     *
     * @return array{built_at: string, pages: list<array<string, mixed>>, cras: list<array<string, mixed>>, totals: array<string, int|float>}
     */
    public function build(): array
    {
        $names = (array) config('exclusive_leads.page_leads.pages', []);
        $empty = ['set_aside' => 0, 'listed' => 0, 'reached' => 0, 'replied' => 0, 'via_cra' => 0, 'via_cra_sales' => 0.0, 'from_texts' => 0, 'from_texts_sales' => 0.0, 'own' => 0, 'untouched' => 0];
        $pages = collect($names)->mapWithKeys(fn (string $name, string $id) => [(string) $id => ['id' => (string) $id, 'name' => $name,
            'split_on' => null, 'from' => null, 'to' => null, ...$empty]])->all();
        $cras = [];
        $craIds = User::whereNotNull('pancake_name')->get(['id', 'pancake_name']);
        $craSellers = PancakeAccounts::craBySeller($craIds)->map(fn (User $cra) => $cra->id);
        $tz = config('segmentation.timezone');
        $fromTexts = $this->fromTexts(array_map('strval', array_keys($names)));

        ExclusivePageLead::query()->whereIn('page_id', array_map('strval', array_keys($names)))
            ->join('leads', 'leads.id', '=', 'exclusive_page_leads.lead_id')
            ->orderBy('exclusive_page_leads.id')
            ->select(['exclusive_page_leads.id', 'exclusive_page_leads.lead_id', 'exclusive_page_leads.user_id', 'exclusive_page_leads.page_id',
                'exclusive_page_leads.created_at as split_at', 'leads.phone_number', 'leads.delivered_date', 'leads.processed_at'])
            ->toBase()
            ->chunkById(self::CHUNK, function (Collection $rows) use (&$pages, &$cras, $craSellers, $fromTexts, $empty, $tz) {
                $rows = $rows->map(fn ($row) => [...(array) $row, 'phone' => LeadGenerator::normalizePhone((string) $row->phone_number),
                    'split' => CarbonImmutable::parse($row->split_at, 'UTC')]);
                $phones = $rows->pluck('phone')->filter()->unique()->values()->all();
                $listed = ExclusiveListLead::whereIn('lead_id', $rows->pluck('lead_id')->all())->distinct()->pluck('lead_id')->flip();
                $texted = RestockReminder::whereIn('phone_key', $phones)->where('status', RestockReminder::SENT)
                    ->selectRaw('phone_key, max(sent_at) as last_at')->groupBy('phone_key')->pluck('last_at', 'phone_key');
                $replied = SmsReply::whereIn('phone_key', $phones)->selectRaw('phone_key, max(received_at) as last_at')->groupBy('phone_key')->pluck('last_at', 'phone_key');
                $orders = PancakeOrder::whereIn('phone_key', $phones)
                    ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', [PancakeOrder::CANCELED, self::REMOVED]))
                    ->get(['phone_key', 'ordered_at', 'seller_name', 'shecom_sales', 'items_total', 'total_price', 'total_discount'])->groupBy('phone_key');

                foreach ($rows as $row) {
                    $after = fn ($at) => $at !== null && CarbonImmutable::parse($at, 'UTC')->gte($row['split']);
                    $bought = ($orders[$row['phone']] ?? collect())->filter(fn (PancakeOrder $order) => $order->ordered_at->gte($row['split']));
                    $viaCra = $bought->filter(fn (PancakeOrder $order) => isset($craSellers[PancakeEngagement::staffKey($order->seller_name)]));
                    $confirmed = collect($fromTexts[$row['phone']] ?? [])->filter(fn (array $order) => $order['at']->gte($row['split']));
                    $isListed = isset($listed[$row['lead_id']]);
                    $isReached = $row['processed_at'] !== null || $after($texted[$row['phone']] ?? null);
                    $figures = [
                        'set_aside' => 1,
                        'listed' => (int) $isListed,
                        'reached' => (int) $isReached,
                        'replied' => (int) $after($replied[$row['phone']] ?? null),
                        'via_cra' => (int) $viaCra->isNotEmpty(),
                        'via_cra_sales' => (float) $viaCra->sum(fn (PancakeOrder $order) => $order->sales()),
                        'from_texts' => $confirmed->count(),
                        'from_texts_sales' => (float) $confirmed->sum('amount'),
                        'own' => (int) ($bought->isNotEmpty() && $viaCra->isEmpty()),
                        'untouched' => (int) (! $isListed && ! $isReached),
                    ];

                    $page = &$pages[$row['page_id']];
                    $day = CarbonImmutable::parse($row['split'])->timezone($tz)->toDateString();
                    $page['split_on'] = min($page['split_on'] ?? $day, $day);
                    $delivered = substr((string) $row['delivered_date'], 0, 10);
                    if ($delivered !== '') {
                        $page['from'] = min($page['from'] ?? $delivered, $delivered);
                        $page['to'] = max($page['to'] ?? $delivered, $delivered);
                    }
                    $cras[$row['user_id']] ??= ['user_id' => (int) $row['user_id'], ...$empty];
                    foreach ($figures as $key => $value) {
                        $page[$key] += $value;
                        $cras[$row['user_id']][$key] += $value;
                    }
                    unset($page);
                }
            }, 'exclusive_page_leads.id', 'id');

        $names = User::whereIn('id', array_keys($cras))->get(['id', 'name', 'display_name'])->keyBy('id');
        $cras = collect($cras)->map(fn (array $row) => [...$row, 'name' => $names[$row['user_id']]?->displayName() ?? 'Unknown'])
            ->sortByDesc('reached')->values()->all();
        $pages = collect($pages)->filter(fn (array $page) => $page['set_aside'] > 0)->values()->all();
        $totals = collect(array_keys($empty))->mapWithKeys(fn (string $key) => [$key => array_sum(array_column($pages, $key))])->all();

        return ['built_at' => now()->toIso8601String(), 'pages' => $pages, 'cras' => $cras, 'totals' => $totals];
    }

    /**
     * The orders confirmed from our texts (Orders Confirmed, canceled left out) since these pages were first split,
     * by phone. A week at a time, as the texting snapshot, so a busy month's texts are never all in memory at once.
     *
     * @param  list<string>  $pageIds
     * @return array<string, list<array{at: CarbonImmutable, amount: float}>>
     */
    private function fromTexts(array $pageIds): array
    {
        $tz = config('segmentation.timezone');
        $first = ExclusivePageLead::whereIn('page_id', $pageIds)->min('created_at');
        if ($first === null) {
            return [];
        }
        $today = CarbonImmutable::now($tz)->startOfDay();
        $found = [];
        for ($start = CarbonImmutable::parse($first, 'UTC')->timezone($tz)->startOfDay(); $start->lte($today); $start = $start->addWeek()) {
            foreach (app(SmsOrdersFromTexts::class)->between(null, $start, $start->addDays(6)->min($today)) as $order) {
                if (! $order['canceled']) {
                    $found[$order['phone_key']][] = ['at' => $order['ordered_at'], 'amount' => (float) $order['amount']];
                }
            }
        }

        return $found;
    }
}
