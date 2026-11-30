<?php

namespace App\Observers;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Notifications\StockAlertNotification;
use App\Services\Catalog\StockRequests;
use Illuminate\Support\Facades\Notification;

/**
 * Tells the shop when a size/color crosses into "running low", sells out, or comes back for buyers who asked for it
 * while it was sold out. Only the crossing counts,
 * so editing an item that is already low does not repeat the alert.
 */
class ProductVariantObserver
{
    public function updated(ProductVariant $variant): void
    {
        if (! $variant->wasChanged('stock_qty')) {
            return;
        }

        $before = (int) $variant->getOriginal('stock_qty');
        $now = $variant->stock_qty;

        // Sold out, now back: buyers who asked for it meanwhile are waiting to hear.
        if ($before <= 0 && $now > 0) {
            app(StockRequests::class)->restocked($variant);
        }

        $threshold = (int) config('businessos.stock.low_threshold');

        $level = match (true) {
            $now <= 0 && $before > 0 => StockAlertNotification::OUT,
            $now > 0 && $now <= $threshold && $before > $threshold => StockAlertNotification::LOW,
            default => null,
        };

        if ($level === null) {
            return;
        }

        $product = Product::query()->find($variant->product_id);
        $shop = Shop::query()->find($variant->shop_id);

        // Hidden products are not on sale, so their stock is nobody's worry.
        if ($product === null || $shop === null || ! $product->is_active) {
            return;
        }

        Notification::send($shop->recipients(), new StockAlertNotification($variant, $product->name, $level));
    }
}
