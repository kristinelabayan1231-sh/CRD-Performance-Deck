<?php

namespace App\Console\Commands;

use App\Models\ExclusivePageLead;
use App\Models\Lead;
use App\Models\User;
use App\Services\ExclusiveLeads;
use App\Services\SharedBuddySplit;
use Illuminate\Console\Command;

class SplitSharedBuddy extends Command
{
    protected $signature = 'leads:split-shared-buddy
        {--apply : Set the leads aside for the CRAs. Without it, only reports.}
        {--nightly : Run by the schedule: does nothing until a first --apply has been run by hand.}';

    protected $description = "Deal a free buddy account's customers (exclusive_leads.shared_buddies) out evenly to the exclusive CRAs";

    public function handle(SharedBuddySplit $split): int
    {
        if ($this->option('nightly') && ! ExclusivePageLead::where('page_id', 'like', ExclusiveLeads::SHARED_PREFIX.'%')->exists()) {
            $this->comment('No split yet: the first one is run by hand (leads:split-shared-buddy, then --apply).');

            return self::SUCCESS;
        }

        $plan = $split->plan(Lead::today());
        if ($plan['cras']->isEmpty()) {
            $this->warn('No active CRA is on the Exclusive Lead Tracker.');

            return self::SUCCESS;
        }

        $this->info('Free buddy accounts: '.implode(', ', SharedBuddySplit::accounts()));
        $this->table(['CRA', 'Customers before', 'Dealt now', 'Customers after'], $plan['cras']->map(fn (User $cra) => [
            $cra->displayName(), $plan['before'][$cra->id] ?? 0, $plan['dealt'][$cra->id] ?? 0, ($plan['before'][$cra->id] ?? 0) + ($plan['dealt'][$cra->id] ?? 0),
        ])->all());
        $this->table(['Left out', 'Customers'], collect($plan['skipped'])->map(fn (int $n, string $why) => [str_replace('_', ' ', ucfirst($why)), $n])->values()->all());
        $this->line(sprintf('Leads to set aside: %d (%d of them for customers dealt earlier).', count($plan['deal']), $plan['added_to_earlier']));

        if (! $this->option('apply')) {
            $this->comment('Dry run: nothing saved. Run again with --apply to save.');

            return self::SUCCESS;
        }

        $this->info('Set aside '.$split->apply($plan['deal']).' leads.');

        return self::SUCCESS;
    }
}
