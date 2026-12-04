<?php

namespace App\Services;

use App\Models\CustomerAccount;
use App\Models\CustomerLink;
use App\Models\PancakeOrder;
use Illuminate\Support\Facades\Cache;

/**
 * Whether a customer is a reseller or buys for personal use, from the Pancake tags CRAs put on their orders
 * (config customers.buyer_type_tags): the latest tagged order decides, and an order with both tags counts as reseller.
 * Merged numbers count as one customer. A customer set by hand on High AOV CVR & VIP before the tags existed keeps
 * that until one of their orders is tagged.
 */
class BuyerTypes
{
    public const RESELLER = 'reseller';

    public const PERSONAL = 'personal';

    /** How long the worked-out types are kept: tags synced since show within this long. */
    private const CACHE_MINUTES = 5;

    /**
     * Every customer with a buyer type, by main number.
     *
     * @return array<string, string> main number => reseller|personal
     */
    public function all(): array
    {
        // Plain arrays only in the cache (it doesn't unserialize objects). Numeric phone keys come back as ints.
        $cached = Cache::remember('customers.buyer_types', now()->addMinutes(self::CACHE_MINUTES), fn () => $this->build());

        $types = [];
        foreach ($cached as $key => $type) {
            $types[(string) $key] = $type;
        }

        return $types;
    }

    /**
     * The buyer type of each of these numbers' customers, by number (numbers without one left out).
     *
     * @param  list<string>  $phoneKeys
     * @return array<string, string> number => reseller|personal
     */
    public function forNumbers(array $phoneKeys): array
    {
        $phoneKeys = array_values(array_unique(array_filter(array_map('strval', $phoneKeys))));
        if ($phoneKeys === []) {
            return [];
        }

        $all = $this->all();
        if ($all === []) {
            return [];
        }

        $primaries = $this->primariesOf($phoneKeys);
        $types = [];
        foreach ($phoneKeys as $key) {
            $type = $all[$primaries[$key] ?? $key] ?? null;
            if ($type !== null) {
                $types[$key] = $type;
            }
        }

        return $types;
    }

    /**
     * Every number (merged ones too) of the customers of $type, for filtering a list by number.
     *
     * @return list<string>
     */
    public function numbersOf(string $type): array
    {
        $primaries = array_keys(array_filter($this->all(), fn (string $own) => $own === $type));
        $numbers = array_map('strval', $primaries);

        foreach (array_chunk($numbers, 1000) as $chunk) {
            foreach (CustomerLink::whereIn('primary_phone_key', $chunk)->pluck('phone_key') as $member) {
                $numbers[] = (string) $member;
            }
        }

        return array_values(array_unique($numbers));
    }

    /**
     * @return array<string, string>
     */
    private function build(): array
    {
        $tags = config('customers.buyer_type_tags');
        $types = [];

        // Set by hand before the tags: kept until a tagged order says otherwise.
        foreach (CustomerAccount::whereIn('buyer_type', [self::RESELLER, self::PERSONAL])->pluck('buyer_type', 'phone_key') as $key => $type) {
            $types[(string) $key] = $type;
        }

        $orders = PancakeOrder::query()
            ->where(fn ($query) => $query->whereJsonContains('tags', $tags[self::RESELLER])->orWhereJsonContains('tags', $tags[self::PERSONAL]))
            ->whereNotNull('phone_key')
            ->orderByDesc('ordered_on')->orderByDesc('ordered_at')->orderByDesc('id')
            ->get(['phone_key', 'tags']);

        $primaries = $this->primariesOf($orders->pluck('phone_key')->map(fn ($key) => (string) $key)->unique()->values()->all());
        $tagged = [];

        foreach ($orders as $order) {
            $key = $primaries[(string) $order->phone_key] ?? (string) $order->phone_key;
            // Newest first: the customer's latest tagged order decides.
            if (isset($tagged[$key])) {
                continue;
            }

            $ids = array_map('intval', $order->tags ?? []);
            $tagged[$key] = in_array($tags[self::RESELLER], $ids, true) ? self::RESELLER : self::PERSONAL;
        }

        foreach ($tagged as $key => $type) {
            $types[(string) $key] = $type;
        }

        return $types;
    }

    /**
     * Each number => its customer's main number (merged numbers count as one customer).
     *
     * @param  list<string>  $phoneKeys
     * @return array<string, string>
     */
    private function primariesOf(array $phoneKeys): array
    {
        $primaries = [];
        foreach (array_chunk($phoneKeys, 1000) as $chunk) {
            foreach (CustomerLink::whereIn('phone_key', $chunk)->pluck('primary_phone_key', 'phone_key') as $key => $primary) {
                $primaries[(string) $key] = (string) $primary;
            }
        }

        return $primaries;
    }
}
