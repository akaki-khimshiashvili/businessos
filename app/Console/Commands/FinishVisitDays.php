<?php

namespace App\Console\Commands;

use App\Services\Booking\VisitHistory;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('visits:finish-days')]
#[Description('Mark the visits of days that are over and nobody marked as done')]
class FinishVisitDays extends Command
{
    public function handle(VisitHistory $history): int
    {
        $this->components->info('Marked '.$history->finishDays().' visit(s) as done.');

        return self::SUCCESS;
    }
}
