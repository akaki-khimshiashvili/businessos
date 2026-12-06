<?php

namespace App\Jobs;

use App\Models\Scopes\ShopScope;
use App\Models\ShopifyStore;
use App\Services\Shopify\ShopifyApiException;
use App\Services\Shopify\ShopifyProductPusher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A product deleted here is hidden in Shopify (status DRAFT). Nothing is ever deleted in Shopify.
 */
class ArchiveShopifyProduct implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $storeId, public string $productGid) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [20, 90];
    }

    public function handle(ShopifyProductPusher $pusher): void
    {
        $store = ShopifyStore::withoutGlobalScope(ShopScope::class)->find($this->storeId);

        if ($store === null || $store->status === ShopifyStore::STATUS_ERROR) {
            return;
        }

        try {
            $pusher->archive($store, $this->productGid);
        } catch (ShopifyApiException $exception) {
            if (! $exception->isUnauthorized()) {
                throw $exception;
            }

            $store->markFailed($exception);
        }
    }
}
