<?php

namespace App\Services\Shopify;

use App\Jobs\ArchiveShopifyProduct;
use App\Jobs\PushShopifyOrderStatus;
use App\Jobs\PushShopifyProduct;
use App\Jobs\PushShopifyStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Scopes\ShopScope;
use App\Models\ShopifyStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Decides, for the observers, whether a change made here goes to Shopify, and queues it. Nothing is queued while data
 * from Shopify is being written (ShopifySync::receiving) or when the shop has no working Shopify store.
 */
class ShopifyPushes
{
    /** Seconds a product send waits, so a form save (product, then its variants) goes out as one. */
    private const PRODUCT_DELAY = 5;

    /** Seconds an order status send waits, so a quick change of mind goes out once. */
    private const ORDER_DELAY = 3;

    /** Seconds a stock send waits, so quick changes go out together. */
    private const STOCK_DELAY = 3;

    /** The shop's Shopify store when changes here should reach it. */
    public function storeFor(int $shopId): ?ShopifyStore
    {
        if (ShopifySync::isReceiving()) {
            return null;
        }

        return ShopifyStore::withoutGlobalScope(ShopScope::class)
            ->where('shop_id', $shopId)
            ->where('status', '!=', ShopifyStore::STATUS_ERROR)
            ->first();
    }

    /**
     * A new product goes to Shopify (when the shop allows it and the product is on sale), a linked one is updated.
     */
    public function product(Product $product): void
    {
        $store = $this->storeFor($product->shop_id);

        if ($store === null) {
            return;
        }

        if ($product->shopify_id === null && ! ($store->push_new_products && $product->is_active)) {
            return;
        }

        PushShopifyProduct::dispatch($product->id)->delay(now()->addSeconds(self::PRODUCT_DELAY));
    }

    /**
     * A stock change made here waits on the variant as a delta and is sent shortly.
     */
    public function stock(ProductVariant $variant, int $delta): void
    {
        if ($delta === 0 || blank($variant->shopify_inventory_item_id) || $this->storeFor($variant->shop_id) === null) {
            return;
        }

        ProductVariant::withoutGlobalScopes()->whereKey($variant->id)->increment('shopify_pending_delta', $delta);
        PushShopifyStock::dispatch($variant->id)->delay(now()->addSeconds(self::STOCK_DELAY));
    }

    /**
     * A status change made here on an order placed in Shopify is sent to Shopify (fulfilled, delivered or cancelled).
     * Without the permission to change orders, the change stays here and one line is logged.
     */
    public function orderStatus(Order $order): void
    {
        $store = $this->storeFor($order->shop_id);

        if ($store === null) {
            return;
        }

        if (! $store->canWriteOrders()) {
            if (Cache::add("shopify-order-scope-warned-{$store->id}", true, now()->addDay())) {
                Log::warning('Shopify order status not sent: the store has not approved changing orders', ['store' => $store->domain]);
            }

            return;
        }

        PushShopifyOrderStatus::dispatch($order->id)->delay(now()->addSeconds(self::ORDER_DELAY));
    }

    public function deleted(Product $product): void
    {
        $store = $product->shopify_id !== null ? $this->storeFor($product->shop_id) : null;

        if ($store !== null) {
            ArchiveShopifyProduct::dispatch($store->id, (string) $product->shopify_id);
        }
    }
}
