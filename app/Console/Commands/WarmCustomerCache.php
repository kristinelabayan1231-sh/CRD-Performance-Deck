<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Services\CustomerChurn;
use App\Services\CustomerDatabase;
use App\Services\HighValueCustomers;
use App\Support\DashboardRange;
use App\Support\WorkingDate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WarmCustomerCache extends Command
{
    protected $signature = 'customers:warm-cache {--force : Work it out even when nothing changed}';

    protected $description = 'Work out the Customer Database\'s default tab (tiles, first page, Possible match, earlier-orders progress) the High AOV & VIP list and the Dashboard\'s customer tiles and churn for this month ahead of time, so the pages open from the cache';

    /**
     * Everything the Customer Database, High AOV & VIP and churn are worked out from. Each row they read moves its
     * table's updated_at or id when it changes (no code deletes from them).
     */
    private const INPUTS = ['pancake_orders', 'logistics_orders', 'delivered_orders', 'leads', 'customer_histories', 'customer_accounts',
        'customer_links', 'customer_claims', 'cvr_order_entries', 'users', 'settings'];

    /** The inputs' stamp and when the last full run started. */
    private const LAST_RUN_KEY = 'customers.warm_cache.last_run';

    /**
     * A full run at least this often even when nothing changed (the warmed results are kept for
     * CustomerDatabase::WARM_MINUTES), which also picks up a new deploy and the lookups' own expiry, as before
     * within minutes.
     */
    private const FULL_RUN_MINUTES = 6;

    public function handle(CustomerDatabase $customers, HighValueCustomers $highValue, CustomerChurn $churn): int
    {
        $started = microtime(true);
        $startedAt = now()->timestamp;
        $stamp = $this->inputsStamp();
        $last = Cache::get(self::LAST_RUN_KEY);

        // Nothing it reads changed since the last full run, and that run's results are still cached: they'd come out
        // the same. It used to read every order again every 2 minutes, most of the database's work on Railway.
        if (! $this->option('force') && is_array($last) && $last['stamp'] === $stamp
            && $startedAt - $last['at'] < self::FULL_RUN_MINUTES * 60) {
            $this->info('Customer Database cache up to date: nothing changed.');

            return self::SUCCESS;
        }

        CustomerDatabase::$refreshing = true;

        try {
            // The same filters the Customers tab opens with: every delivery, no search, highest total spent first.
            $counts = $customers->cachedCounts([]);
            foreach ([null, 'possible_match'] as $segment) {
                $customers->cachedList(['from' => null, 'to' => null, 'search' => null, 'segment' => $segment, 'sort' => 'spent'], $counts);
            }
            $customers->cachedHistoryProgress();
            $highValue->all();

            // The Dashboard as it opens (this month to today): Retained / Repeat counts and churn.
            $month = DashboardRange::fromFilters([], WorkingDate::realToday());
            $customers->cachedCounts(['from' => $month->from, 'to' => $month->to, 'search' => null]);
            $churn->cached($month->from, $month->to);
        } finally {
            CustomerDatabase::$refreshing = false;
        }

        // The stamp from before the run: anything saved while it ran makes the next run a full one.
        Cache::put(self::LAST_RUN_KEY, ['stamp' => $stamp, 'at' => $startedAt], now()->addMinutes(CustomerDatabase::WARM_MINUTES));

        $summary = 'Customer Database cache ready in '.round(microtime(true) - $started, 1).'s.';
        $this->info($summary);
        // Runs in the background, so its output is lost: log it for the host's logs.
        Log::info("customers:warm-cache {$summary}");

        return self::SUCCESS;
    }

    /**
     * A stamp of everything the results depend on: each input's newest id and updated_at (indexed, so a few
     * milliseconds), the days they're counted to and the cache version.
     */
    private function inputsStamp(): string
    {
        $tables = array_map(fn (string $table) => (array) DB::table($table)->selectRaw('max(id) as id, max(updated_at) as at')->first(), self::INPUTS);

        return md5(json_encode([
            $tables,
            now(config('segmentation.timezone'))->toDateString(),
            WorkingDate::realToday()->toDateString(),
            Lead::today()->toDateString(),
            Cache::get('customers.cache_version', 0),
        ]));
    }
}
