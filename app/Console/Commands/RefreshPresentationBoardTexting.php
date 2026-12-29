<?php

namespace App\Console\Commands;

use App\Services\PresentationBoardPageLeads;
use App\Services\PresentationBoardTexting;
use Illuminate\Console\Command;

class RefreshPresentationBoardTexting extends Command
{
    protected $signature = 'presentation-board:refresh-texting';

    protected $description = "Take the Presentation Board's snapshots of what texting and the AI agent contributed this month, and of the unpublished pages' leads";

    public function handle(PresentationBoardTexting $texting, PresentationBoardPageLeads $pageLeads): int
    {
        $texting->refresh();
        $pageLeads->refresh();
        $this->info('Presentation Board texting, AI and unpublished pages figures refreshed.');

        return self::SUCCESS;
    }
}
