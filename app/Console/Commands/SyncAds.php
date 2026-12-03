<?php

namespace App\Console\Commands;

use App\Jobs\SyncAdAccount;
use App\Models\AdAccount;
use App\Models\Scopes\ShopScope;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ads:sync')]
#[Description('Bring every connected ad account\'s ads and numbers from Meta, and renew each shop\'s advice')]
class SyncAds extends Command
{
    public function handle(): int
    {
        $ids = AdAccount::withoutGlobalScope(ShopScope::class)->pluck('id');

        foreach ($ids as $id) {
            SyncAdAccount::dispatch($id);
        }

        $this->components->info('Queued '.$ids->count().' ad account(s).');

        return self::SUCCESS;
    }
}
