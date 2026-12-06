<?php

namespace App\Services\Shopify;

use App\Models\ProductVariant;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the two-way sync from echoing: everything that writes data coming from Shopify runs inside receiving(), and
 * the observers that would send changes to Shopify stay quiet while it does.
 */
class ShopifySync
{
    private static int $receiving = 0;

    /**
     * Runs the callback with pushing to Shopify suppressed (nestable).
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function receiving(Closure $callback): mixed
    {
        self::$receiving++;

        try {
            return $callback();
        } finally {
            self::$receiving--;
        }
    }

    public static function isReceiving(): bool
    {
        return self::$receiving > 0;
    }

    /**
     * Held while a stock change is being sent to Shopify, so a stock count read from Shopify meanwhile is not applied
     * (it would not include the change yet).
     */
    public static function pushLockKey(int $variantId): string
    {
        return "shopify-stock-push-{$variantId}";
    }

    /**
     * What stock a variant here should show when Shopify says it has this many: Shopify's count plus the changes made
     * here that Shopify has not been told yet (a sale not pushed yet must not be wiped out).
     */
    public static function localStockFor(int $shopifyQuantity, int $pendingDelta): int
    {
        return min(max(0, $shopifyQuantity + $pendingDelta), 1_000_000);
    }

    /**
     * Sets a variant's stock from what Shopify reports. Skipped (the next check catches up) while a push of that
     * variant is in flight.
     */
    public static function applyRemoteStock(int $variantId, int $shopifyQuantity): void
    {
        $lock = Cache::lock(self::pushLockKey($variantId), 120);

        if (! $lock->get()) {
            return;
        }

        try {
            self::receiving(function () use ($variantId, $shopifyQuantity): void {
                DB::transaction(function () use ($variantId, $shopifyQuantity): void {
                    $variant = ProductVariant::withoutGlobalScopes()->lockForUpdate()->find($variantId);

                    if ($variant === null) {
                        return;
                    }

                    $target = self::localStockFor($shopifyQuantity, $variant->shopify_pending_delta);

                    if ($variant->stock_qty !== $target) {
                        $variant->stock_qty = $target;
                        $variant->save();
                    }
                });
            });
        } finally {
            $lock->release();
        }
    }
}
