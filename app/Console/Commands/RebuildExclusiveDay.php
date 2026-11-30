<?php

namespace App\Console\Commands;

use App\Models\ExclusiveReservedLead;
use App\Models\Lead;
use App\Models\User;
use App\Services\ExclusiveLeads;
use App\Services\ExclusiveLeadTagging;
use App\Services\HighValueCustomers;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('leads:rebuild-exclusive-day
    {--apply : Make the changes. Without it, only reports what would change.}
    {--tag-limit=2000 : Most tags to swap in Pancake for each CRA}
    {--tags-since= : Only orders changed since this real day (default: today), so earlier months\' tags and exclusive sales stay}')]
#[Description("Rebuild today's Exclusive Lead Tracker lists after an ownership rule changed: align the High AOV / VIP CRAs, move untouched leads to their own CRA, hold again, and swap wrong POS tags")]
class RebuildExclusiveDay extends Command
{
    public function handle(ExclusiveLeads $exclusive, ExclusiveLeadTagging $tagging, HighValueCustomers $highValue): int
    {
        $apply = (bool) $this->option('apply');
        $day = Lead::today();
        $cras = $exclusive->cras()->filter(fn (User $cra) => $cra->isExclusiveOn($day))->values();
        $names = $cras->mapWithKeys(fn (User $cra) => [$cra->id => $cra->displayName()]);

        $tagsSince = CarbonImmutable::parse($this->option('tags-since') ?: WorkingDate::realToday()->toDateString(), config('segmentation.timezone'))->startOfDay()->timezone(config('app.timezone'));
        $this->info("Lead day {$day->toDateString()}: ".$cras->map->displayName()->join(', '));
        $aligned = $highValue->alignToOwners($apply);
        $this->line("High AOV / VIP customers whose saved CRA follows their own CRA by orders: {$aligned}");

        $moves = $cras->mapWithKeys(fn (User $cra) => [$cra->id => $exclusive->notTheirs($cra, $day)]);
        foreach ($cras as $cra) {
            $to = $moves[$cra->id]->countBy(fn (array $move) => $move['to'] === null ? 'the pool' : ($names[$move['to']] ?? 'CRA #'.$move['to']));
            $this->line("  {$cra->displayName()}: ".$moves[$cra->id]->count().' untouched leads off today\'s list'.($to->isEmpty() ? '' : ' ('.$to->map(fn (int $n, string $where) => "{$n} to {$where}")->join(', ').')'));
        }
        $held = ExclusiveReservedLead::whereIn('user_id', $cras->pluck('id'))->count();
        $this->line("Held leads to hold again under the rule: {$held}");

        if (! $apply) {
            foreach ($cras as $cra) {
                $this->line("  {$cra->displayName()}: ".$tagging->swapOthersTags($cra, $cras, 0, $tagsSince, false)['found'].' orders changed since '.$tagsSince->timezone(config('segmentation.timezone'))->format('M j').' with their tag whose customer is another CRA\'s');
            }
            $this->comment('Nothing was changed. Run again with --apply.');

            return self::SUCCESS;
        }

        ExclusiveReservedLead::whereIn('user_id', $cras->pluck('id'))->delete();
        foreach ($cras as $cra) {
            $exclusive->moveOff($cra, $day, $moves[$cra->id]);
        }
        foreach ($cras as $cra) {
            $this->line("  {$cra->displayName()}: today's list rebuilt, ".$exclusive->syncCra($cra->fresh(), $day).' leads added');
        }
        // The month's full target held again for each CRA (7,000 by default), as the leads lined up before the rebuild.
        foreach ($cras as $cra) {
            ['held' => $nowHeld, 'most' => $most] = $exclusive->holding($cra->fresh(), $day);
            $added = $exclusive->holdMore($cra->fresh(), $day, max(0, $most - $nowHeld)) ?? 0;
            $this->line("  {$cra->displayName()}: {$added} more held, ".number_format($nowHeld + $added).' held for the month\'s days ahead (target room '.number_format($most).')');
        }

        // Leads that left a CRA have their tag taken off by the tag sync (untagLeft); tags put on by hand are swapped here.
        $tagged = $tagging->taggedCras($day);
        foreach ($tagged as $cra) {
            $swap = $tagging->swapOthersTags($cra, $tagged, max(0, (int) $this->option('tag-limit')), $tagsSince);
            $this->line("  {$cra->displayName()}: {$swap['swapped']} tags swapped to the customer's own CRA, {$swap['failed']} failed");
        }

        return self::SUCCESS;
    }
}
