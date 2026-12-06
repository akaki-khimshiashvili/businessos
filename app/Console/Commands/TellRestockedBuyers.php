<?php

namespace App\Console\Commands;

use App\Jobs\TellBuyersItIsBack;
use App\Services\Catalog\StockRequests;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('stock:tell-waiting')]
#[Description('Tell buyers that sizes they waited for are back in stock (in the shop\'s daytime only: what came back at night waits for the morning)')]
class TellRestockedBuyers extends Command
{
    /**
     * Every size with waiting buyers is queued; each job checks the daytime on its own shop's clock.
     */
    public function handle(StockRequests $stockRequests): int
    {
        $variants = $stockRequests->variantsToTell();

        foreach ($variants as $variantId) {
            TellBuyersItIsBack::dispatch($variantId);
        }

        $this->components->info('Queued '.count($variants).' size(s) to tell waiting buyers about.');

        return self::SUCCESS;
    }
}
