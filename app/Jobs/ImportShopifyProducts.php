<?php

namespace App\Jobs;

use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\ShopifyStore;
use App\Services\Catalog\CatalogTranslator;
use App\Services\Shopify\ShopifyApiException;
use App\Services\Shopify\ShopifyOrderImporter;
use App\Services\Shopify\ShopifyProductImporter;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Imports all products of a shop's connected Shopify store (see ShopifyProductImporter). The result, or the reason it
 * failed, is kept on the store for the Connected accounts page.
 */
class ImportShopifyProducts implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 1800;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public int $storeId) {}

    public function uniqueId(): string
    {
        return (string) $this->storeId;
    }

    public function handle(ShopifyProductImporter $importer, ShopifyOrderImporter $orders, CurrentShop $currentShop): void
    {
        $store = ShopifyStore::withoutGlobalScope(ShopScope::class)->find($this->storeId);
        $shop = $store !== null ? Shop::query()->find($store->shop_id) : null;

        if ($store === null || $shop === null) {
            return;
        }

        $currentShop->runAs($shop, function () use ($store, $importer, $orders): void {
            $store->update(['status' => ShopifyStore::STATUS_IMPORTING, 'last_error' => null, 'import_total' => null, 'import_done' => 0]);

            try {
                $summary = $importer->run($store);
                $orders->backfill($store);
            } catch (ShopifyApiException $exception) {
                Log::warning('Shopify import failed', ['store' => $store->domain, 'error' => $exception->getMessage()]);
                $store->update([
                    'status' => ShopifyStore::STATUS_ERROR,
                    'last_error' => $exception->isUnauthorized() ? __('Shopify login expired. Connect again.') : mb_strimwidth($exception->getMessage(), 0, 250, '…'),
                ]);

                return;
            } catch (Throwable $exception) {
                report($exception);
                $store->update(['status' => ShopifyStore::STATUS_ERROR, 'last_error' => __('The import stopped unexpectedly. Try importing again.')]);

                return;
            }

            $store->update(['status' => ShopifyStore::STATUS_ACTIVE, 'last_error' => null, 'imported_at' => now(), 'import_summary' => $summary]);

            // Shopify catalogs are mostly in English: the products get Georgian names (and keep the English one).
            if (app(CatalogTranslator::class)->available()) {
                TranslateCatalog::dispatch($store->shop_id);
            }
        });
    }
}
