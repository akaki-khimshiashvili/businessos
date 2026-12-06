<?php

namespace App\Jobs;

use App\Models\Product;
use App\Models\Shop;
use App\Services\Catalog\CatalogTranslator;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fills in the English names the shop's products and categories are missing, in the background (after a product is
 * saved or imported without one, or when the owner asks for all of them). One run at a time per shop.
 */
class TranslateCatalog implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 120;

    public function __construct(public int $shopId) {}

    public function uniqueId(): string
    {
        return (string) $this->shopId;
    }

    public function handle(CurrentShop $currentShop, CatalogTranslator $translator): void
    {
        $shop = Shop::query()->find($this->shopId);

        if ($shop === null || ! $translator->available()) {
            return;
        }

        $currentShop->runAs($shop, function () use ($shop, $translator): void {
            // Products linked to Shopify without an English name: what Shopify shows as their title may change below.
            $linked = Product::query()->whereNotNull('shopify_id')->where(fn ($query) => $query->whereNull('name_en')->orWhere('name_en', ''))->pluck('name', 'id');

            $translator->fillMissing($shop);

            // Only the English pass leaves the name as it was; the Georgian pass sets the English name to Shopify's title.
            Product::query()->whereKey($linked->keys()->all())->whereNotNull('name_en')->where('name_en', '!=', '')->get(['id', 'name'])
                ->filter(fn (Product $product): bool => $product->name === $linked[$product->id])
                ->each(fn (Product $product) => PushShopifyProduct::dispatch($product->id)->delay(now()->addSeconds(5)));
        });
    }
}
