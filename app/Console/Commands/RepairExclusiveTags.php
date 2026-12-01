<?php

namespace App\Console\Commands;

use App\Models\ExclusiveLeadTag;
use App\Models\PancakeOrder;
use App\Models\User;
use App\Services\ExclusiveLeadTagging;
use App\Services\PancakeClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('leads:repair-exclusive-tags
    {--apply : Save what Pancake shows. Without it, only reports.}
    {--chunk=200 : Orders read from Pancake at a time}')]
#[Description('Re-read in Pancake the orders whose exclusive tag was marked failed (Pancake had dropped a tag deleted from the shop) and record the tags they really carry')]
class RepairExclusiveTags extends Command
{
    public function handle(PancakeClient $pancake): int
    {
        $apply = (bool) $this->option('apply');
        $done = ['read' => 0, 'tagged' => 0, 'not_tagged' => 0, 'not_found' => 0];

        $tagOf = User::whereNotNull('exclusive_tag_id')->pluck('exclusive_tag_id', 'id')->map(fn ($id) => (int) $id);

        ExclusiveLeadTag::whereNotNull('failed_at')->with('lead:id,order_id')->orderBy('id')
            ->chunkById(max(10, (int) $this->option('chunk')), function ($rows) use ($pancake, $apply, $tagOf, &$done) {
                $numbers = $rows->map(fn (ExclusiveLeadTag $row) => $row->lead ? ExclusiveLeadTagging::orderNumber($row->lead) : null)->filter()->unique()->values()->all();
                // Read only: the orders' tags as Pancake has them now.
                $live = collect($pancake->ordersByNumber($numbers))
                    ->keyBy(fn (array $order) => (string) ($order['display_id'] ?? ''))
                    ->map(fn (array $order) => PancakeClient::tagIds($order));
                $done['read'] += $live->count();

                foreach ($rows as $row) {
                    $number = $row->lead ? ExclusiveLeadTagging::orderNumber($row->lead) : null;
                    if ($number === null || ! $live->has($number)) {
                        $done['not_found']++;

                        continue;
                    }
                    $tags = $live[$number];
                    $isTagged = in_array($tagOf[$row->user_id] ?? 0, $tags, true);
                    $done[$isTagged ? 'tagged' : 'not_tagged']++;

                    if ($apply) {
                        PancakeOrder::where('pancake_order_id', $number)->first()?->update(['tags' => $tags, 'conversion_type' => PancakeOrder::conversionTypeFor($tags)]);
                        if ($isTagged) {
                            $row->update(['tagged_at' => now(), 'failed_at' => null, 'last_error' => null]);
                        }
                    }
                }

                $this->line("  read {$done['read']} orders so far");
            });

        $this->info("Orders read: {$done['read']}. Carry the CRA's tag: {$done['tagged']}. Don't: {$done['not_tagged']} (tried again by the tag sync). Not found: {$done['not_found']}.");
        if (! $apply) {
            $this->comment('Nothing was saved. Run again with --apply.');
        }

        return self::SUCCESS;
    }
}
