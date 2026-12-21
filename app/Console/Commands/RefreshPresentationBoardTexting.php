<?php

namespace App\Console\Commands;

use App\Services\PresentationBoardTexting;
use Illuminate\Console\Command;

class RefreshPresentationBoardTexting extends Command
{
    protected $signature = 'presentation-board:refresh-texting';

    protected $description = "Take the Presentation Board's snapshot of what texting and the AI agent contributed this month";

    public function handle(PresentationBoardTexting $texting): int
    {
        $texting->refresh();
        $this->info('Presentation Board texting and AI figures refreshed.');

        return self::SUCCESS;
    }
}
