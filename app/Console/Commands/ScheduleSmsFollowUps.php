<?php

namespace App\Console\Commands;

use App\Models\RestockReminder;
use App\Services\RestockReminders;
use App\Services\SmsAiAgent;
use App\Services\SmsReservations;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ScheduleSmsFollowUps extends Command
{
    protected $signature = 'reminders:follow-up
        {--date= : The day the texts were sent (Y-m-d, real date); today when left out}
        {--recycle-only : Only put customers with no reply or reorder back in the backlog (texts sent 7 days before --date)}';

    protected $description = 'Add a follow-up text 7 days later for customers texted today who haven\'t reordered, or move them to No response after the last one; with follow-ups off, put customers with no reply or reorder back in the backlog';

    public function handle(RestockReminders $reminders, SmsAiAgent $agent, SmsReservations $reservations): int
    {
        $day = $this->option('date') ? CarbonImmutable::parse($this->option('date')) : WorkingDate::realToday();
        if ($this->option('recycle-only')) {
            $recycled = $reminders->recycleUnordered($day);
            $summary = "Back to the backlog on {$day->toDateString()}: {$recycled['recycled']} of {$recycled['checked']} customers texted with no reply or reorder.";
            $this->info($summary);
            Log::info("reminders:follow-up --recycle-only {$summary}");

            return self::SUCCESS;
        }

        $result = $reminders->scheduleFollowUps($day);

        $summary = "Follow-ups for texts sent {$day->toDateString()}: {$result['follow_ups']} added, {$result['no_response']} moved to No response, {$result['stopped']} stopped (said they ordered or aren't interested, or talked on the phone).";
        // Said yes to the AI, then went quiet mid-order: a yes gets no follow-ups, so Ready to order (the CRA calls them).
        $quiet = $agent->handOverQuietOrders();
        $summary .= " {$quiet} who said yes to the AI and went quiet moved to Ready to order.";
        $summary .= ' '.$reservations->closeOrdered().' reservations closed (ordered).';
        if (! RestockReminder::followUpsOn()) {
            $recycled = $reminders->recycleUnordered($day);
            $summary .= " {$recycled['recycled']} of {$recycled['checked']} customers texted with no reply or reorder went back to the backlog.";
        }
        $this->info($summary);
        Log::info("reminders:follow-up {$summary}");

        return self::SUCCESS;
    }
}
