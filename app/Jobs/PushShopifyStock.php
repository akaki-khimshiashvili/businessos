<?php

namespace App\Jobs;

use App\Models\ProductVariant;
use App\Models\Scopes\ShopScope;
use App\Models\ShopifyStore;
use App\Services\Shopify\ShopifyApiException;
use App\Services\Shopify\ShopifyStockPusher;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends a variant's waiting stock change to Shopify (see ShopifyStockPusher). One waits per variant; a change made
 * while it runs queues the next one, so quick changes go out together and none is left behind.
 */
class PushShopifyStock implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $uniqueFor = 300;

    public function __construct(public int $variantId) {}

    public function uniqueId(): string
    {
        return (string) $this->variantId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 30, 60, 120];
    }

    public function handle(ShopifyStockPusher $pusher): void
    {
        try {
            if (! $pusher->push($this->variantId)) {
                $this->release(5);
            }
        } catch (ShopifyApiException $exception) {
            if ($exception->isUnauthorized()) {
                $variant = ProductVariant::withoutGlobalScopes()->find($this->variantId);
                ShopifyStore::withoutGlobalScope(ShopScope::class)->where('shop_id', $variant?->shop_id)->first()?->markFailed($exception);

                return;
            }

            throw $exception;
        }
    }
}
