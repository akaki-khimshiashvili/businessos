<?php

namespace App\Jobs;

use App\Models\Scopes\ShopScope;
use App\Models\ShopifyStore;
use App\Services\Shopify\ShopifyApiException;
use App\Services\Shopify\ShopifyPoller;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Checks one connected Shopify store for changes webhooks did not deliver (see ShopifyPoller). At most one check per
 * store waits or runs at a time.
 */
class PollShopifyStore implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    /** The lock is released when the job ends; this only clears it if a worker died mid-job. */
    public int $uniqueFor = 900;

    public function __construct(public int $storeId) {}

    public function uniqueId(): string
    {
        return (string) $this->storeId;
    }

    public function handle(ShopifyPoller $poller): void
    {
        $store = ShopifyStore::withoutGlobalScope(ShopScope::class)->find($this->storeId);

        if ($store === null || $store->status !== ShopifyStore::STATUS_ACTIVE) {
            return;
        }

        try {
            $poller->poll($store);
        } catch (ShopifyApiException $exception) {
            Log::warning('Shopify check failed', ['store' => $store->domain, 'error' => $exception->getMessage()]);

            if ($exception->isUnauthorized()) {
                $store->markFailed($exception);
            }
        }
    }
}
