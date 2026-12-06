<?php

namespace App\Console\Commands;

use App\Jobs\PollShopifyStore;
use App\Models\Scopes\ShopScope;
use App\Models\ShopifyStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Queues a check of every connected Shopify store for product and stock changes that webhooks did not deliver. The
 * scheduler runs it every minute.
 */
#[Signature('shopify:poll')]
#[Description('Check connected Shopify stores for product and stock changes')]
class PollShopify extends Command
{
    public function handle(): int
    {
        $stores = ShopifyStore::withoutGlobalScope(ShopScope::class)->where('status', ShopifyStore::STATUS_ACTIVE)->get();

        foreach ($stores as $store) {
            PollShopifyStore::dispatch($store->id);
            $this->components->twoColumnDetail($store->domain, 'queued');
        }

        return self::SUCCESS;
    }
}
