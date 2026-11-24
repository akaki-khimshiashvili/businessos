<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Services\Catalog\ProductPhotoMatcher;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('products:fingerprint')]
#[Description('Fingerprint product photos so photos buyers send can be matched to products (new photos are done on save)')]
class FingerprintProductPhotos extends Command
{
    public function handle(ProductPhotoMatcher $photos, CurrentShop $currentShop): int
    {
        $done = 0;

        Product::withoutGlobalScope(ShopScope::class)
            ->whereNotNull('image_path')
            ->whereNull('image_hash')
            ->orderBy('shop_id')
            ->chunkById(100, function ($products) use ($photos, $currentShop, &$done): void {
                foreach ($products as $product) {
                    $currentShop->runAs(Shop::query()->findOrFail($product->shop_id), fn () => $photos->remember($product));
                    $done++;
                }
            });

        $this->components->info("Fingerprinted {$done} product photos.");

        return self::SUCCESS;
    }
}
