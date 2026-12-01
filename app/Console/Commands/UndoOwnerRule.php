<?php

namespace App\Console\Commands;

use App\Models\CustomerAccount;
use App\Models\CustomerLink;
use App\Models\ExclusiveReservedLead;
use App\Models\Lead;
use App\Models\PancakeOrder;
use App\Models\User;
use App\Services\ExclusiveLeads;
use App\Services\ExclusiveLeadTagging;
use App\Services\LeadGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

#[Signature('leads:undo-owner-rule
    {--since=2026-11-30 21:00 : When the owner-by-orders rule first ran (app timezone): only orders changed since are checked}
    {--apply : Make the changes. Without it, only reports what would change.}')]
#[Description('Undo the owner-by-orders rule (PR #227): High AOV / VIP customers get their saved CRA back, their untouched leads and holds go back, and the POS tags are swapped back')]
class UndoOwnerRule extends Command
{
    public function handle(ExclusiveLeads $exclusive, ExclusiveLeadTagging $tagging): int
    {
        $apply = (bool) $this->option('apply');
        $day = Lead::today();
        $cras = $exclusive->cras()->keyBy('id');

        // Each customer's CRA before the rule and the CRA it moved them to; only those still on that CRA (not set by hand since).
        $changes = DB::table('high_value_cra_changes')->orderBy('id')->get()->groupBy('phone_key')
            ->map(fn (Collection $rows) => ['from' => (int) $rows->first()->from_cra_id, 'to' => (int) $rows->last()->to_cra_id]);
        $customers = CustomerAccount::whereIn('phone_key', $changes->keys())->where('cra_set_by_hand', false)->get(['id', 'phone_key', 'assigned_cra_id'])
            ->filter(fn (CustomerAccount $account) => (int) $account->assigned_cra_id === $changes[$account->phone_key]['to'])
            ->mapWithKeys(fn (CustomerAccount $account) => [(string) $account->phone_key => $changes[$account->phone_key]]);
        $this->info("High AOV / VIP customers given back their saved CRA: {$customers->count()} of {$changes->count()} logged");

        // Every number of those customers, to the customer's main number.
        $primaryOf = $customers->keys()->mapWithKeys(fn (string $key) => [$key => $key])
            ->union(CustomerLink::whereIn('primary_phone_key', $customers->keys())->pluck('primary_phone_key', 'phone_key')->map(fn ($key) => (string) $key));
        $changeFor = fn (string $phone): ?array => $customers->get($primaryOf->get($phone, ''));

        // Their untouched leads with the CRA the rule gave them to, and leads held for that CRA, go back to the saved CRA.
        $leads = $primaryOf->keys()->chunk(500)->flatMap(fn (Collection $keys) => Lead::query()
            ->whereIn('phone_number', $keys->flatMap(fn (string $key) => [$key, '0'.$key, '63'.$key, '+63'.$key])->values()->all())
            ->untouched()->get());
        $held = ExclusiveReservedLead::whereIn('lead_id', $leads->pluck('id'))->get()->keyBy('lead_id');
        $kept = $cras->map(fn (User $cra) => $exclusive->keptFromBefore($cra)->pluck('lead_id')->flip());
        $back = collect();
        $holds = collect();
        foreach ($leads as $lead) {
            $change = $changeFor(LeadGenerator::normalizePhone((string) $lead->phone_number));
            if ($change === null || ! $cras->has($change['from'])) {
                continue;
            }
            if ((int) $lead->assigned_to === $change['to'] && $cras->has($change['to']) && ! $kept[$change['to']]->has($lead->id)) {
                $back->push(['lead' => $lead, 'to' => $change['from']]);
            } elseif ((int) ($held->get($lead->id)?->user_id) === $change['to']) {
                $holds->push(['hold' => $held[$lead->id], 'to' => $change['from']]);
            }
        }
        $this->line('  Untouched leads moved back: '.$this->byPair($back->map(fn (array $move) => [(int) $move['lead']->assigned_to, $move['to']]), $cras));
        $this->line('  Held leads moved back: '.$this->byPair($holds->map(fn (array $move) => [(int) $move['hold']->user_id, $move['to']]), $cras));

        // The tag follows the leads moved back: their orders swap the new CRA's tag for the saved CRA's. Other orders of these
        // customers changed since the rule ran swap too, unless the new CRA sold the order or its lead stays with them
        // (worked, or on their list before the keep day).
        $movedBack = $back->map(fn (array $move) => $move['lead']->id)->flip();
        $movedBackOrders = $back->map(fn (array $move) => (string) $move['lead']->order_id)->filter()->flip();
        $staying = Lead::whereIn('order_id', PancakeOrder::whereIn('phone_key', $primaryOf->keys())->select('pancake_order_id'))
            ->whereNotNull('assigned_to')->get(['id', 'order_id', 'assigned_to'])
            ->reject(fn (Lead $lead) => $movedBack->has($lead->id))->groupBy('order_id');
        $swaps = PancakeOrder::where(fn ($q) => $q->whereIn('phone_key', $primaryOf->keys())->where('updated_at', '>=', CarbonImmutable::parse($this->option('since'))))
            ->orWhereIn('pancake_order_id', $movedBackOrders->keys())
            ->get(['id', 'pancake_order_id', 'phone_key', 'seller_name', 'tags'])
            ->map(function (PancakeOrder $order) use ($changeFor, $cras, $staying, $movedBackOrders): ?array {
                $change = $changeFor((string) $order->phone_key);
                $from = $cras->get($change['to'] ?? 0);
                $to = $cras->get($change['from'] ?? 0);
                $tags = collect($order->tags ?? [])->map(fn ($tag) => (int) $tag);
                $leadMovedBack = $movedBackOrders->has((string) $order->pancake_order_id);
                if ($from === null || $to === null || ! $from->exclusive_tag_id || ! $to->exclusive_tag_id
                    || ! $tags->contains((int) $from->exclusive_tag_id) || $tags->contains((int) $to->exclusive_tag_id)
                    || (! $leadMovedBack && mb_strtolower(trim((string) $order->seller_name)) === mb_strtolower(trim((string) $from->pancake_name)))
                    || collect($staying->get($order->pancake_order_id, []))->contains(fn (Lead $lead) => (int) $lead->assigned_to === $from->id)) {
                    return null;
                }

                return ['order' => (string) $order->pancake_order_id, 'from' => $from, 'to' => $to];
            })->filter()->values();
        $this->line('  Orders whose tag goes back: '.$this->byPair($swaps->map(fn (array $swap) => [$swap['from']->id, $swap['to']->id]), $cras));

        if (! $apply) {
            $this->comment('Nothing was changed. Run again with --apply.');

            return self::SUCCESS;
        }

        foreach ($back->groupBy('to') as $to => $moves) {
            $exclusive->giveBack($cras[$to], $day, $moves->pluck('lead'));
        }
        foreach ($holds as ['hold' => $hold, 'to' => $to]) {
            $hold->forceFill(['user_id' => $to])->save();
        }
        DB::transaction(function () use ($customers) {
            foreach ($customers as $key => $change) {
                CustomerAccount::where('phone_key', $key)->where('assigned_cra_id', $change['to'])->where('cra_set_by_hand', false)
                    ->update(['assigned_cra_id' => $change['from'], 'assigned_at' => now()]);
            }
            DB::table('high_value_cra_changes')->delete();
        });

        $failed = 0;
        foreach ($swaps as $swap) {
            try {
                $tagging->swapTag($swap['order'], (int) $swap['from']->exclusive_tag_id, (int) $swap['to']->exclusive_tag_id);
            } catch (RuntimeException $e) {
                $failed++;
                $this->warn("  #{$swap['order']}: {$e->getMessage()}");
            }
        }

        $this->info("Done: {$customers->count()} saved CRAs back, {$back->count()} leads and {$holds->count()} holds moved back, "
            .($swaps->count() - $failed)." tags swapped back, {$failed} failed.");

        return self::SUCCESS;
    }

    /**
     * "12 (9 July Ann → Regina, 3 Lhea → Joanna Rose)" from [from id, to id] pairs.
     *
     * @param  Collection<int, array{0: int, 1: int}>  $pairs
     * @param  Collection<int, User>  $cras
     */
    private function byPair(Collection $pairs, Collection $cras): string
    {
        if ($pairs->isEmpty()) {
            return '0';
        }
        $name = fn (int $id) => $cras->get($id)?->displayName() ?? "#{$id}";

        return $pairs->count().' ('.$pairs->countBy(fn (array $pair) => $name($pair[0]).' → '.$name($pair[1]))
            ->sortDesc()->map(fn (int $count, string $pair) => "{$count} {$pair}")->join(', ').')';
    }
}
