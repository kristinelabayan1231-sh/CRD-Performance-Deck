<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\LeadTransfer;
use App\Models\User;
use App\Services\ExclusiveLeads;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('leads:return-exclusive-moves
    {cra : Display name of the CRA the leads were taken from}
    {--after= : Moves made from this time (app timezone, e.g. "2026-11-30 21:00")}
    {--before= : Moves made before this time}
    {--apply : Give them back. Without it, only reports.}')]
#[Description('Give an exclusive CRA back the leads the rules moved off them in a time window, when nobody has touched them since')]
class ReturnExclusiveMoves extends Command
{
    public function handle(ExclusiveLeads $exclusive): int
    {
        $cra = User::where('display_name', $this->argument('cra'))->where('is_active', true)->first();
        if ($cra === null || ! $this->option('after') || ! $this->option('before')) {
            $this->error('Give an active CRA\'s display name, --after and --before.');

            return self::FAILURE;
        }

        // Rule moves only (no supervisor), off this CRA, in the window.
        $transfers = LeadTransfer::where('from_user_id', $cra->id)->whereNull('transferred_by')
            ->whereBetween('created_at', [CarbonImmutable::parse($this->option('after')), CarbonImmutable::parse($this->option('before'))])
            ->get(['lead_id', 'to_user_id']);
        $leads = Lead::whereIn('id', $transfers->pluck('lead_id'))->untouched()->get()
            ->filter(fn (Lead $lead) => $lead->assigned_to === $transfers->firstWhere('lead_id', $lead->id)?->to_user_id)->values();

        $this->info("{$cra->displayName()}: {$transfers->count()} leads moved off in the window, {$leads->count()} still untouched with the CRA they went to.");
        if (! $this->option('apply')) {
            $this->comment('Nothing was changed. Run again with --apply.');

            return self::SUCCESS;
        }

        $exclusive->giveBack($cra, Lead::today(), $leads);
        $this->info("Given back to {$cra->displayName()}: {$leads->count()}. Their tags follow with the next tag sync.");

        return self::SUCCESS;
    }
}
