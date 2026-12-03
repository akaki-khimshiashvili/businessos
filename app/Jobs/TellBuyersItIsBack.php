<?php

namespace App\Jobs;

use App\Models\ProductVariant;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Services\Catalog\StockRequests;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A sold-out size is back in stock: buyers who asked for it hear so (see StockRequests::tellWaitingBuyers).
 *
 * Queued, so saving the product never waits on Meta.
 */
class TellBuyersItIsBack implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $variantId) {}

    public function handle(StockRequests $stockRequests, CurrentShop $currentShop): void
    {
        $variant = ProductVariant::withoutGlobalScope(ShopScope::class)->find($this->variantId);
        $shop = $variant !== null ? Shop::query()->find($variant->shop_id) : null;

        if ($variant === null || $shop === null) {
            return;
        }

        $currentShop->runAs($shop, fn () => $stockRequests->tellWaitingBuyers($variant));
    }
}
