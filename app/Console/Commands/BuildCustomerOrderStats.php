<?php

namespace App\Console\Commands;

use App\Services\CustomerOrderStats;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class BuildCustomerOrderStats extends Command
{
    protected $signature = 'reminders:order-stats';

    protected $description = 'Refresh the order history (orders, RTS, spend, reorder rhythm) of customers with restock texts waiting, for ranking the text queue';

    public function handle(CustomerOrderStats $stats): int
    {
        $count = $stats->refreshWaiting();
        $this->info("Order stats refreshed for {$count} customers.");
        Log::info("reminders:order-stats refreshed {$count} customers");

        return self::SUCCESS;
    }
}
