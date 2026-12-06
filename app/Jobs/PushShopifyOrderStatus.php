<?php

namespace App\Jobs;

use App\Models\Order;
use App\Models\Scopes\ShopScope;
use App\Models\ShopifyStore;
use App\Services\Shopify\ShopifyApiException;
use App\Services\Shopify\ShopifyOrderPusher;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends the new status of an order placed in Shopify to Shopify (see ShopifyOrderPusher). One waits per order, so
 * quick changes go out once with the final status.
 */
class PushShopifyOrderStatus implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 300;

    public function __construct(public int $orderId) {}

    public function uniqueId(): string
    {
        return (string) $this->orderId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [15, 60];
    }

    public function handle(ShopifyOrderPusher $pusher): void
    {
        try {
            $pusher->push($this->orderId);
        } catch (ShopifyApiException $exception) {
            if ($exception->isUnauthorized()) {
                $order = Order::withoutGlobalScopes()->find($this->orderId);
                ShopifyStore::withoutGlobalScope(ShopScope::class)->where('shop_id', $order?->shop_id)->first()?->markFailed($exception);

                return;
            }

            throw $exception;
        }
    }
}
