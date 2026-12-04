<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Ready to order → Information, like Pancake's customer panel: the customer's notes and latest orders, each with its
 * status steps, items, address, tags and waybill (courier, tracking number, the printed waybill PDF, delivery attempts).
 * Read from Pancake when a customer is opened and kept a few minutes; nothing is stored. A CRA's note is added to the
 * customer in Pancake, so sellers there see it too.
 */
class PancakeCustomerPanel
{
    /** Minutes a customer's orders and notes are kept before Pancake is read again. */
    private const CACHE_MINUTES = 5;

    /** The steps an order goes through, shown on each order: status => label. */
    private const STEPS = [0 => 'New', 1 => 'Confirmed', 2 => 'Shipped', 3 => 'Delivered'];

    /** Pancake POS order statuses. */
    private const STATUSES = [
        0 => 'New', 1 => 'Confirmed', 2 => 'Shipped', 3 => 'Delivered', 4 => 'Returning', 5 => 'Returned', 6 => 'Canceled',
        8 => 'Packing', 9 => 'Waiting for pickup', 11 => 'Waiting for stock', 12 => 'Waiting to print', 13 => 'Printed',
        15 => 'Partly returned', 16 => 'Paid', 17 => 'Waiting to confirm', 20 => 'Purchased',
    ];

    /** Statuses shown in red: the order didn't reach the customer. */
    private const FAILED = [4, 5, 6, 15];

    public function __construct(private PancakeClient $pancake) {}

    /**
     * @return array{customer_id: ?string, notes: list<array{message: string, by: string, at: ?CarbonImmutable}>, orders: list<array<string, mixed>>}
     *
     * @throws RuntimeException when Pancake can't be read
     */
    public function for(string $phoneKey): array
    {
        // Only Pancake's plain answer is cached: the cache can't hold objects (cache.serializable_classes), so dates
        // cached as CarbonImmutable would come back broken.
        $orders = Cache::remember($this->cacheKey($phoneKey), now()->addMinutes(self::CACHE_MINUTES), fn () => $this->pancake->customerOrders($phoneKey));
        $customer = collect($orders)->pluck('customer')->filter()->first() ?? [];

        return [
            'customer_id' => $customer['customer_id'] ?? null,
            'notes' => collect($customer['notes'] ?? [])
                ->filter(fn (array $note) => empty($note['removed_at']) && trim((string) ($note['message'] ?? '')) !== '')
                ->sortByDesc(fn (array $note) => (int) ($note['created_at'] ?? 0))
                ->map(fn (array $note) => [
                    'message' => trim((string) $note['message']),
                    'by' => (string) ($note['created_by']['fb_name'] ?? '') ?: 'Pancake',
                    'at' => isset($note['created_at']) ? CarbonImmutable::createFromTimestampMs((int) $note['created_at']) : null,
                ])->values()->all(),
            'orders' => array_map(fn (array $order) => $this->order($order), $orders),
        ];
    }

    /**
     * Add $by's note to the customer in Pancake, signed with the CRA's name.
     *
     * @throws RuntimeException when the customer isn't in Pancake or Pancake refuses the note
     */
    public function addNote(string $phoneKey, string $message, User $by): void
    {
        $customerId = $this->for($phoneKey)['customer_id'];
        if (! $customerId) {
            throw new RuntimeException('This customer has no order in Pancake yet, so there is nowhere to save the note.');
        }

        $this->pancake->addCustomerNote($customerId, trim($message).' — '.$by->displayName().' (CRD)');
        Cache::forget($this->cacheKey($phoneKey));
    }

    public function forget(string $phoneKey): void
    {
        Cache::forget($this->cacheKey($phoneKey));
    }

    private function cacheKey(string $phoneKey): string
    {
        return 'ready-to-order.panel.'.$phoneKey;
    }

    /**
     * One order as the Information tab shows it.
     *
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private function order(array $order): array
    {
        $status = (int) ($order['status'] ?? 0);
        $history = collect($order['status_history'] ?? []);
        $partner = is_array($order['partner'] ?? null) ? $order['partner'] : [];
        $address = $order['shipping_address'] ?? [];

        return [
            'number' => (string) ($order['id'] ?? $order['display_id'] ?? ''),
            'page' => $order['page']['name'] ?? null,
            'status' => self::STATUSES[$status] ?? ucfirst(str_replace('_', ' ', (string) ($order['status_name'] ?? 'Unknown'))),
            'tone' => match (true) {
                in_array($status, self::FAILED, true) => 'bad',
                $status === 3 || $status === 16 => 'good',
                default => 'neutral',
            },
            // Each step's first time in the history; a step passed without its own entry still counts as done.
            'steps' => collect(self::STEPS)->map(fn (string $label, int $step) => [
                'label' => $label,
                'at' => $this->time($history->firstWhere('status', $step)['updated_at'] ?? null),
                'done' => $history->contains('status', $step) || ($status >= $step && $status <= 3),
            ])->values()->all(),
            'name' => (string) ($order['bill_full_name'] ?? ''),
            'phone' => (string) ($order['bill_phone_number'] ?? ''),
            'address' => (string) ($address['full_address'] ?? collect([$address['address'] ?? null, $address['commune_name'] ?? null, $address['district_name'] ?? null, $address['province_name'] ?? null])->filter()->join(', ')),
            'items' => collect($order['items'] ?? [])->map(fn (array $item) => [
                'name' => trim((string) ($item['variation_info']['name'] ?? 'Product')),
                'quantity' => (int) ($item['quantity'] ?? 1),
            ])->all(),
            'total' => (int) round((float) ($order['total_price'] ?? 0)),
            'cod' => (int) round((float) ($order['cod'] ?? 0)),
            'created_at' => $this->time($order['inserted_at'] ?? null),
            'updated_at' => $this->time($order['updated_at'] ?? null),
            'seller' => $order['assigning_seller']['name'] ?? null,
            'note' => trim((string) ($order['note'] ?? '')) ?: null,
            'note_print' => trim((string) ($order['note_print'] ?? '')) ?: null,
            'tags' => collect($order['tags'] ?? [])->map(fn ($tag) => is_array($tag) ? ($tag['name'] ?? null) : null)->filter()->values()->all(),
            'waybill' => ($partner['extend_code'] ?? null) ? [
                'courier' => trim(preg_replace('/\s+Phi$/i', '', (string) ($partner['partner_name'] ?? 'Courier'))),
                'tracking' => (string) $partner['extend_code'],
                'status' => ucfirst(str_replace('_', ' ', (string) ($partner['partner_status'] ?? ''))) ?: null,
                'attempts' => isset($partner['count_of_delivery']) ? (int) $partner['count_of_delivery'] : null,
                'picked_up_at' => $this->time($partner['picked_up_at'] ?? null),
                'delivered_at' => $status === 3 ? $this->time($history->firstWhere('status', 3)['updated_at'] ?? null) : null,
                'rider' => $partner['delivery_name'] ?? null,
                'sort_code' => $partner['sort_code'] ?? null,
                'url' => filter_var($partner['printed_form'] ?? null, FILTER_VALIDATE_URL) && str_starts_with((string) $partner['printed_form'], 'https://') ? $partner['printed_form'] : null,
            ] : null,
        ];
    }

    /** Pancake's times are UTC without a zone. */
    private function time(?string $value): ?CarbonImmutable
    {
        return $value ? CarbonImmutable::parse($value, 'UTC') : null;
    }
}
