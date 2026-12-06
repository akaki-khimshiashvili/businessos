<?php

namespace App\Jobs;

use App\Models\ProductVariant;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\ShopifyStore;
use App\Services\Catalog\CatalogTranslator;
use App\Services\Shopify\ShopifyApiException;
use App\Services\Shopify\ShopifyOrderImporter;
use App\Services\Shopify\ShopifyPoller;
use App\Services\Shopify\ShopifyProductImporter;
use App\Services\Shopify\ShopifyStockPusher;
use App\Services\Shopify\ShopifySync;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The owner's "Sync with Shopify" button: everything the automatic sync does, right now, in a safe order.
 *
 * 1. Stock changes made here that Shopify has not been told yet are sent first, so reading Shopify's counts next
 *    cannot lose a sale.
 * 2. All products are read from Shopify and brought up to date (the same import as "Import again").
 * 3. All stock counts are compared and products gone from Shopify are hidden.
 */
class SyncShopifyNow implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public int $uniqueFor = 1800;

    public function __construct(public int $storeId) {}

    public function uniqueId(): string
    {
        return (string) $this->storeId;
    }

    public function handle(ShopifyStockPusher $stock, ShopifyProductImporter $importer, ShopifyPoller $poller, CurrentShop $currentShop): void
    {
        $store = ShopifyStore::withoutGlobalScope(ShopScope::class)->find($this->storeId);
        $shop = $store !== null ? Shop::query()->find($store->shop_id) : null;

        if ($store === null || $shop === null) {
            return;
        }

        $currentShop->runAs($shop, function () use ($store, $stock, $importer, $poller): void {
            $started = now();
            $store->update(['status' => ShopifyStore::STATUS_IMPORTING, 'last_error' => null, 'import_total' => null, 'import_done' => 0]);

            try {
                ShopifySync::receiving(function () use ($store, $stock, $importer, $poller): void {
                    ProductVariant::query()->where('shopify_pending_delta', '!=', 0)->whereNotNull('shopify_inventory_item_id')->pluck('id')
                        ->each(function (int $id) use ($stock): void {
                            try {
                                $stock->push($id);
                            } catch (ShopifyApiException $exception) {
                                if ($exception->isUnauthorized()) {
                                    throw $exception;
                                }

                                // The change stays on the variant (counted in the stock read below) and is sent by the next round.
                                Log::warning('Shopify stock not sent', ['variant' => $id, 'error' => $exception->getMessage()]);
                            }
                        });

                    $summary = $importer->run($store);
                    $store->update(['imported_at' => now(), 'import_summary' => $summary]);
                    app(ShopifyOrderImporter::class)->backfill($store);
                    $poller->sweepStock($store);
                });
            } catch (ShopifyApiException $exception) {
                Log::warning('Shopify sync failed', ['store' => $store->domain, 'error' => $exception->getMessage()]);
                $store->markFailed($exception);

                return;
            } catch (Throwable $exception) {
                report($exception);
                $store->update(['status' => ShopifyStore::STATUS_ERROR, 'last_error' => __('The sync stopped unexpectedly. Try again.')]);

                return;
            }

            $store->update(['status' => ShopifyStore::STATUS_ACTIVE, 'last_error' => null, 'polled_at' => $started, 'stock_checked_at' => now()]);

            if (app(CatalogTranslator::class)->available()) {
                TranslateCatalog::dispatch($store->shop_id);
            }
        });
    }
}
