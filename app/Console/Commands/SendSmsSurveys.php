<?php

namespace App\Console\Commands;

use App\Services\SmsSurveys;
use Illuminate\Console\Command;

class SendSmsSurveys extends Command
{
    protected $signature = 'reminders:surveys';

    protected $description = 'Sundays: each CRA phone sends the next waiting feedback survey (up to 5 a Sunday); closes unanswered ones';

    public function handle(SmsSurveys $surveys): int
    {
        $this->info($surveys->sendDue().' surveys started.');

        return self::SUCCESS;
    }
}
