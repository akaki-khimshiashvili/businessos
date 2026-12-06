<?php

namespace App\Jobs;

use App\Models\Product;
use App\Models\Scopes\ShopScope;
use App\Models\ShopifyStore;
use App\Services\Shopify\ShopifyApiException;
use App\Services\Shopify\ShopifyProductPusher;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends a product made or edited here to Shopify (see ShopifyProductPusher). One waits per product, so a form save that
 * touches the product and its variants goes out as one send.
 */
class PushShopifyProduct implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public int $uniqueFor = 600;

    public function __construct(public int $productId) {}

    public function uniqueId(): string
    {
        return (string) $this->productId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [20, 90];
    }

    public function handle(ShopifyProductPusher $pusher): void
    {
        $product = Product::withoutGlobalScopes()->find($this->productId);
        $store = $product !== null ? ShopifyStore::withoutGlobalScope(ShopScope::class)->where('shop_id', $product->shop_id)->first() : null;

        if ($product === null || $store === null || $store->status === ShopifyStore::STATUS_ERROR) {
            return;
        }

        try {
            $pusher->push($store, $product);
        } catch (ShopifyApiException $exception) {
            if (! $exception->isUnauthorized()) {
                throw $exception;
            }

            $store->markFailed($exception);
        }
    }
}
