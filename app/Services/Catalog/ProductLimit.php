<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Support\Tenancy\CurrentShop;

/**
 * How many products a shop may have for sale (products.is_active) on its plan. Every way a product is made or switched
 * on passes through enforce() (see ProductObserver): over the limit it is saved hidden and marked "hidden_by_limit",
 * so imports and the Shopify sync never fail. The pages where a person adds or switches on a product ask hasRoom()
 * first and say why not. Products already for sale are never hidden, also after a move to a smaller plan.
 */
class ProductLimit
{
    public function __construct(private CurrentShop $currentShop) {}

    public function activeCount(Shop $shop): int
    {
        return Product::withoutGlobalScope(ShopScope::class)->where('shop_id', $shop->id)->where('is_active', true)->count();
    }

    /**
     * How many more products can be put up for sale; null when the plan has no limit.
     */
    public function room(Shop $shop): ?int
    {
        $limit = $shop->productLimit();

        return $limit === null ? null : max(0, $limit - $this->activeCount($shop));
    }

    public function hasRoom(Shop $shop, int $products = 1): bool
    {
        $room = $this->room($shop);

        return $room === null || $room >= $products;
    }

    public function message(Shop $shop): string
    {
        return __('Your plan allows :limit products for sale at a time. Hide another product, or choose a bigger plan.', ['limit' => $shop->productLimit()]);
    }

    /**
     * Called before a product is saved: one being put up for sale (a new one, or a hidden one switched on) with no
     * room left stays hidden.
     */
    public function enforce(Product $product): void
    {
        // A new product without the flag set is for sale (the column's default).
        if (! ($product->getAttribute('is_active') ?? true) || ($product->exists && ! $product->isDirty('is_active'))) {
            return;
        }

        $shopId = $product->getAttribute('shop_id') ?? $this->currentShop->id();
        $shop = $shopId !== null ? Shop::query()->find($shopId) : null;

        if ($shop === null) {
            return;
        }

        $hidden = ! $this->hasRoom($shop);

        if ($hidden) {
            $product->is_active = false;
        }

        $product->hidden_by_limit = $hidden;
    }
}
