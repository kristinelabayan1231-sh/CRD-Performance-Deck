<?php

namespace App\Console\Commands;

use App\Services\HighValueCustomers;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('customers:restore-high-value-cras')]
#[Description('Put back the saved High AOV / VIP CRAs moved to the customers\' own CRA by orders (after turning HIGH_VALUE_FOLLOWS_OWNER off)')]
class RestoreHighValueCras extends Command
{
    public function handle(HighValueCustomers $highValue): int
    {
        if (config('customers.high_value_follows_owner')) {
            $this->error('HIGH_VALUE_FOLLOWS_OWNER is still on: turn it off first, or the next run moves them again.');

            return self::FAILURE;
        }

        $this->info($highValue->restoreSavedCras().' customers have their saved High AOV / VIP CRA back.');

        return self::SUCCESS;
    }
}
