<?php

namespace App\Services;

use App\Models\CustomerOrderStat;
use App\Models\PancakeOrder;
use App\Models\RestockReminder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Keeps customer_order_stats for the customers with restock texts waiting, so the every-minute queue can rank them by how
 * likely they are to reorder without reading Pancake orders. One grouped query per chunk of customers.
 */
class CustomerOrderStats
{
    private const CHUNK = 500;

    /**
     * Refresh the stats of every customer with a text to send (pending or queued).
     *
     * @return int customers refreshed
     */
    public function refreshWaiting(): int
    {
        $count = 0;
        RestockReminder::whereIn('status', [RestockReminder::PENDING, RestockReminder::QUEUED])
            ->select('phone_key')->distinct()->orderBy('phone_key')
            ->chunk(self::CHUNK, function ($rows) use (&$count) {
                $count += $this->refresh($rows->pluck('phone_key')->all());
            });

        return $count;
    }

    /**
     * @param  list<string>  $phoneKeys
     * @return int customers refreshed
     */
    public function refresh(array $phoneKeys): int
    {
        $phoneKeys = array_values(array_unique(array_filter($phoneKeys)));
        if ($phoneKeys === []) {
            return 0;
        }

        $returned = implode(', ', PancakeOrder::RETURN_STATUSES);
        $found = PancakeOrder::whereIn('phone_key', $phoneKeys)->whereNotIn('status', PancakeOrder::NOT_COUNTED_STATUSES)
            ->groupBy('phone_key')
            ->selectRaw('phone_key, count(*) as orders, count(distinct ordered_on) as days, sum(case when status in ('.$returned.') then 1 else 0 end) as returned,'
                .' sum('.PancakeOrder::SALES_SQL.') as spent, min(ordered_on) as first_on, max(ordered_on) as last_on')
            ->toBase()->get()->keyBy('phone_key');

        $now = now();
        $rows = array_map(function (string $phoneKey) use ($found, $now) {
            $row = $found[$phoneKey] ?? null;
            $days = (int) ($row->days ?? 0);
            $last = $row?->last_on ? CarbonImmutable::parse($row->last_on) : null;
            $gap = $days >= 2 && $last ? (int) round(CarbonImmutable::parse($row->first_on)->diffInDays($last) / ($days - 1)) : null;

            return [
                'phone_key' => $phoneKey,
                'orders' => min(65535, (int) ($row->orders ?? 0)),
                'returned' => min(65535, (int) ($row->returned ?? 0)),
                'spent' => max(0, (int) round((float) ($row->spent ?? 0))),
                'last_ordered_on' => $last?->toDateString(),
                'gap_days' => $gap,
                'rhythm_until' => $gap ? $last->addDays(2 * $gap)->toDateString() : null,
                'updated_at' => $now,
            ];
        }, $phoneKeys);

        DB::transaction(fn () => CustomerOrderStat::upsert($rows, ['phone_key'], ['orders', 'returned', 'spent', 'last_ordered_on', 'gap_days', 'rhythm_until', 'updated_at']));

        return count($rows);
    }
}
