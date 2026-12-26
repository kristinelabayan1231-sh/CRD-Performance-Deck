<?php

namespace App\Console\Commands;

use App\Models\RestockReminder;
use Illuminate\Console\Command;

class CancelSmsFollowUps extends Command
{
    protected $signature = 'reminders:cancel-follow-ups
        {--apply : Cancel them; without it, only counts what would be cancelled}';

    protected $description = 'Follow-ups are off: cancel every follow-up still waiting (automatic, AI "later" and scheduled), keeping reserve texts';

    public function handle(): int
    {
        if (RestockReminder::followUpsOn()) {
            $this->error('Follow-ups are on (sms_reminders.follow_ups): nothing to cancel.');

            return self::FAILURE;
        }

        $waiting = fn () => RestockReminder::followUpsToSend()->whereNull('handed_at')->whereNull('sms_reservation_id');
        $count = $waiting()->count();

        if (! $this->option('apply')) {
            $this->info("{$count} follow-ups waiting would be cancelled (reserve texts kept). Run with --apply to cancel them.");

            return self::SUCCESS;
        }

        $cancelled = 0;
        $waiting()->select('id')->chunkById(1000, function ($texts) use (&$cancelled) {
            $cancelled += RestockReminder::whereIn('id', $texts->modelKeys())->whereNull('handed_at')
                ->update(['status' => RestockReminder::SKIPPED, 'error' => 'Follow-ups are off', 'queued_at' => null]);
        });
        $this->info("{$cancelled} follow-ups cancelled (reserve texts kept).");

        return self::SUCCESS;
    }
}
