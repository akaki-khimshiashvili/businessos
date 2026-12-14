<?php

namespace App\Observers;

use App\Models\Product;
use App\Services\Catalog\ProductLimit;
use App\Services\Shopify\ShopifyPushes;

/**
 * Sends products made, edited or deleted here to the shop's Shopify store (see ShopifyPushes), and keeps the plan's
 * product limit (see ProductLimit).
 */
class ProductObserver
{
    /** The fields Shopify shows; anything else changing here is no reason to send. */
    private const SENT_FIELDS = ['name', 'name_en', 'description', 'category', 'sell_price', 'cost_price', 'sku', 'is_active', 'image_path'];

    /** The plan's product limit, for every way a product is made or switched on. */
    public function saving(Product $product): void
    {
        app(ProductLimit::class)->enforce($product);
    }

    public function created(Product $product): void
    {
        app(ShopifyPushes::class)->product($product);
    }

    public function updated(Product $product): void
    {
        if ($product->wasChanged(self::SENT_FIELDS)) {
            app(ShopifyPushes::class)->product($product);
        }
    }

    public function deleted(Product $product): void
    {
        app(ShopifyPushes::class)->deleted($product);
    }
}
