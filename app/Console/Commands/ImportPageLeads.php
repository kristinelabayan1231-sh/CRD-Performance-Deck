<?php

namespace App\Console\Commands;

use App\Services\PageLeadImport;
use Illuminate\Console\Command;
use Throwable;

class ImportPageLeads extends Command
{
    protected $signature = 'leads:import-page
        {page : Pancake page id, as listed in exclusive_leads.page_leads.pages}
        {--apply : Save the leads and the split. Without it, only reports.}
        {--fill-page-ids : First fill in the page ID on its orders saved without one, from Pancake}';

    protected $description = "Add an unpublished page's old customers as leads in the pool, split evenly across the exclusive CRAs (a daily share of each CRA's list)";

    public function handle(PageLeadImport $import): int
    {
        $pageId = (string) $this->argument('page');

        try {
            if ($this->option('fill-page-ids')) {
                $this->info('Filled the page ID on '.$import->fillPageIds($pageId).' orders.');
            }

            $plan = $import->plan($pageId);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $leads = collect($plan['leads']);
        $this->info("{$plan['page']}: {$plan['delivered_customers']} customers with a delivered order.");
        $this->table(['Left out', 'Customers'], [
            ['Already in the tracker', $plan['skipped']['in_tracker']],
            ['Ordered again since (any page)', $plan['skipped']['bought_since']],
            ['No Product Consumption product', $plan['skipped']['no_product']],
        ]);
        $this->table(['CRA', 'Split to them', 'Kept as their customer'], collect($plan['share'])
            ->map(fn (int $share, string $name) => [$name, $share, $plan['kept'][$name] ?? 0])
            ->push(['Other CRA (not exclusive)', 0, $plan['kept']['Other CRA (not exclusive)']])
            ->values()->all());
        $this->line(sprintf('New leads: %d (%d CRD, %d FSD), delivered %s to %s.',
            $leads->count(), $leads->where('lead_type', 'crd')->count(), $leads->where('lead_type', 'fsd')->count(),
            $leads->min('delivered_date') ?? '—', $leads->max('delivered_date') ?? '—'));

        if (! $this->option('apply')) {
            $this->comment('Dry run: nothing saved. Run again with --apply to save.');

            return self::SUCCESS;
        }

        $result = $import->apply($pageId, $plan['leads']);
        $this->info("Saved {$result['added']} leads; {$result['shared']} set aside for a CRA's daily share.");

        return self::SUCCESS;
    }
}
