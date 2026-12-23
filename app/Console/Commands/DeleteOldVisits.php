<?php

namespace App\Console\Commands;

use App\Services\Booking\VisitHistory;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('visits:delete-old')]
#[Description('Delete visits a month after they took place, keeping only the numbers of each day')]
class DeleteOldVisits extends Command
{
    public function handle(VisitHistory $history): int
    {
        $this->components->info('Deleted '.$history->deleteOld().' old visit(s).');

        return self::SUCCESS;
    }
}
