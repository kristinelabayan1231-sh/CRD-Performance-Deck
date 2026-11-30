<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\User;
use App\Services\ExclusiveLeads;
use App\Services\ExclusiveLeadTagging;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class SyncExclusiveTags extends Command
{
    protected $signature = 'leads:sync-exclusive-tags
        {--limit=40 : Most orders to tag, and most to untag, in Pancake this run for each CRA}
        {--dry-run : Only report what would change: no lead moves and no Pancake writes}
        {--list : With --dry-run, name every lead that would move}';

    protected $description = 'Keep each exclusive CRA\'s leads and their own POS order tag together';

    public function handle(ExclusiveLeadTagging $tagging, ExclusiveLeads $exclusive): int
    {
        $day = Lead::today();
        $cras = $tagging->taggedCras($day);

        if ($cras->isEmpty()) {
            $this->info('No exclusive CRA with a POS tag today.');

            return self::SUCCESS;
        }

        foreach ($cras as $cra) {
            $this->syncCra($tagging, $exclusive, $cra, $day, $cras);
        }

        return self::SUCCESS;
    }

    /**
     * One exclusive CRA's leads and their own POS tag.
     */
    private function syncCra(ExclusiveLeadTagging $tagging, ExclusiveLeads $exclusive, User $cra, CarbonImmutable $day, Collection $cras): void
    {
        $name = $cra->displayName();
        $limit = max(0, (int) $this->option('limit'));
        $takenOff = $tagging->takenOffInPos($cra);
        $tagged = $tagging->newlyTagged($cra, $day);

        if ($this->option('dry-run')) {
            $this->info("{$name} on {$day->toDateString()}:");
            $this->line("  Tag missing on the synced order, checked in Pancake before leaving them: {$takenOff->count()}");
            $this->line("  Tagged in POS, would join their list: {$tagged->count()}");
            $this->line('  Their month\'s leads whose order still needs the tag: '.$tagging->untaggedLeads($cra)->count());

            if ($this->option('list')) {
                foreach ($takenOff as $lead) {
                    $this->line("  leave | {$lead->id} | {$lead->customer_name} | #".ExclusiveLeadTagging::orderNumber($lead));
                }
                foreach ($tagged as $lead) {
                    $this->line("  join | {$lead->id} | {$lead->customer_name} | #".ExclusiveLeadTagging::orderNumber($lead).' | from '.($lead->assignee?->displayName() ?? 'the pool'));
                }
            }
            $this->comment('Nothing was changed.');

            return;
        }

        $left = $tagging->applyTakenOff($cra, $day, $takenOff);
        $joined = $exclusive->addTagged($cra, $day, $tagged);
        $untag = $tagging->untagLeft($cra, $limit);
        // Her tag put on another exclusive CRA's customer (e.g. tagged by hand): swapped for that CRA's tag.
        $swap = $tagging->swapOthersTags($cra, $cras, $limit, now()->subHours(2));
        $tag = $tagging->tagNext($cra, $limit);

        $this->info("{$name}: {$left['removed']} taken off (tag removed in POS), {$left['kept']} already worked kept, {$joined} tagged leads added.");
        $this->info("Tags: {$tag['already']} already on, {$tag['tagged']} added, {$tag['failed']} failed; {$untag['untagged']} taken off leads that left them, {$untag['failed']} failed; {$swap['swapped']} swapped to the customer's own CRA.");
    }
}
