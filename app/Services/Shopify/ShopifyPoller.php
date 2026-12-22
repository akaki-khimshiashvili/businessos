<?php

namespace App\Services\Shopify;

use App\Jobs\PushShopifyStock;
use App\Jobs\TranslateCatalog;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShopifyStore;
use App\Services\Catalog\CatalogTranslator;
use App\Support\Redactor;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The safety net under the webhooks (which cannot reach every setup): asks Shopify what changed. Products edited since
 * the last check are imported; every few minutes all stock counts are compared and products that vanished from
 * Shopify are hidden here. Everything from Shopify is written in "receiving" mode, so nothing is sent back.
 */
class ShopifyPoller
{
    /** How often (minutes) all stock is compared. */
    public const STOCK_SWEEP_MINUTES = 5;

    /** Products looked at again from before the last check, in case Shopify's clock or a slow write hid one. */
    private const OVERLAP_MINUTES = 2;

    public function __construct(
        private ShopifyClient $shopify,
        private ShopifyProductImporter $importer,
        private ShopifyOrderImporter $orders,
        private CurrentShop $currentShop,
    ) {}

    /**
     * One round for a store.
     *
     * @throws ShopifyApiException When Shopify no longer accepts the login.
     */
    public function poll(ShopifyStore $store): void
    {
        $store->refresh();

        if ($store->status !== ShopifyStore::STATUS_ACTIVE) {
            return;
        }

        $shop = Shop::query()->findOrFail($store->shop_id);
        $started = now();

        $this->currentShop->runAs($shop, function () use ($store, $started): void {
            if (blank($store->location_id)) {
                $this->shopify->locateStockLocation($store);
            }

            // The import that connected the store brought everything: the first check only marks the time.
            if ($store->polled_at !== null) {
                try {
                    $since = $store->polled_at->copy()->subMinutes(self::OVERLAP_MINUTES);
                    $this->importChanged($store, $since);
                    $this->importChangedOrders($store, $since);
                } catch (ShopifyApiException $exception) {
                    if ($exception->isUnauthorized()) {
                        throw $exception;
                    }

                    Log::warning('Shopify product check failed', ['store' => $store->domain, 'error' => Redactor::scrub($exception->getMessage())]);

                    return;
                }
            }

            $store->forceFill(['polled_at' => $started])->save();

            if ($store->stock_checked_at === null || $store->stock_checked_at->lte(now()->subMinutes(self::STOCK_SWEEP_MINUTES))) {
                $this->sweepStock($store);
            }

            $this->resendWaitingStock();
        });
    }

    /**
     * Compares every stock count with Shopify's, and hides products that are no longer in Shopify. Does nothing about
     * removals unless every page was read. Returns whether the sweep completed.
     *
     * @throws ShopifyApiException When Shopify no longer accepts the login.
     */
    public function sweepStock(ShopifyStore $store): bool
    {
        $shop = Shop::query()->findOrFail($store->shop_id);

        return $this->currentShop->runAs($shop, function () use ($store): bool {
            $seen = [];
            $cursor = null;
            $query = <<<'GRAPHQL'
                query ($cursor: String) {
                    productVariants(first: 250, after: $cursor) {
                        pageInfo { hasNextPage endCursor }
                        nodes { id inventoryQuantity inventoryItem { id tracked } product { id } }
                    }
                }
                GRAPHQL;

            try {
                do {
                    $page = (array) ($this->shopify->graphql($store, $query, ['cursor' => $cursor])['productVariants'] ?? []);

                    foreach ((array) ($page['nodes'] ?? []) as $node) {
                        $this->receiveVariantStock((array) $node, $seen);
                    }

                    $hasNext = (bool) ($page['pageInfo']['hasNextPage'] ?? false);
                    $cursor = $page['pageInfo']['endCursor'] ?? null;
                } while ($hasNext && $cursor !== null);
            } catch (ShopifyApiException $exception) {
                if ($exception->isUnauthorized()) {
                    throw $exception;
                }

                Log::warning('Shopify stock check failed', ['store' => $store->domain, 'error' => Redactor::scrub($exception->getMessage())]);

                return false;
            }

            Product::query()->whereNotNull('shopify_id')->pluck('shopify_id')
                ->reject(fn (string $gid): bool => isset($seen[$gid]))
                ->each(fn (string $gid) => $this->importer->markRemoved($store, $gid));

            $store->forceFill(['stock_checked_at' => now()])->save();

            return true;
        });
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, true>  $seen
     */
    private function receiveVariantStock(array $node, array &$seen): void
    {
        $productId = $node['product']['id'] ?? null;

        if (is_string($productId)) {
            $seen[$productId] = true;
        }

        $variant = is_string($node['id'] ?? null) ? ProductVariant::query()->where('shopify_id', $node['id'])->first() : null;

        if ($variant === null) {
            return;
        }

        $itemId = $node['inventoryItem']['id'] ?? null;

        if (is_string($itemId) && $variant->shopify_inventory_item_id !== $itemId) {
            ProductVariant::query()->whereKey($variant->id)->update(['shopify_inventory_item_id' => $itemId]);
        }

        if (($node['inventoryItem']['tracked'] ?? true) === false) {
            return;
        }

        ShopifySync::applyRemoteStock($variant->id, (int) ($node['inventoryQuantity'] ?? 0));
    }

    /**
     * Products edited in Shopify since the given time, imported one by one (a product that fails is logged and skipped).
     *
     * @throws ShopifyApiException
     */
    private function importChanged(ShopifyStore $store, Carbon $since): void
    {
        $filter = "updated_at:>'".$since->copy()->utc()->format('Y-m-d\TH:i:s\Z')."'";
        $query = 'query ($cursor: String, $filter: String) { products(first: 50, after: $cursor, query: $filter, sortKey: UPDATED_AT) { pageInfo { hasNextPage endCursor } nodes { '.ShopifyProductImporter::PRODUCT_FIELDS.' } } }';
        $cursor = null;
        $created = false;

        do {
            $page = (array) ($this->shopify->graphql($store, $query, ['cursor' => $cursor, 'filter' => $filter])['products'] ?? []);

            foreach ((array) ($page['nodes'] ?? []) as $node) {
                try {
                    $created = $this->importer->importNode($store, (array) $node) || $created;
                } catch (Throwable $exception) {
                    Log::warning('Shopify product update failed', ['store' => $store->domain, 'product' => $node['id'] ?? null, 'error' => Redactor::scrub($exception->getMessage())]);
                }
            }

            $hasNext = (bool) ($page['pageInfo']['hasNextPage'] ?? false);
            $cursor = $page['pageInfo']['endCursor'] ?? null;
        } while ($hasNext && $cursor !== null);

        // Products new from Shopify arrive with English names: they get Georgian ones.
        if ($created && app(CatalogTranslator::class)->available()) {
            TranslateCatalog::dispatch($store->shop_id);
        }
    }

    /**
     * Orders changed in Shopify since the given time. A store that has not approved reading orders is skipped; a
     * failed check is logged (a refused login still ends the round).
     *
     * @throws ShopifyApiException When Shopify no longer accepts the login.
     */
    private function importChangedOrders(ShopifyStore $store, Carbon $since): void
    {
        if (! $store->canReadOrders()) {
            return;
        }

        try {
            $this->orders->importUpdatedSince($store, $since);
        } catch (ShopifyApiException $exception) {
            if ($exception->isUnauthorized()) {
                throw $exception;
            }

            Log::warning('Shopify order check failed', ['store' => $store->domain, 'error' => Redactor::scrub($exception->getMessage())]);
        }
    }

    /**
     * A stock change whose send was lost (a worker died, retries ran out) is sent again.
     */
    private function resendWaitingStock(): void
    {
        ProductVariant::query()->where('shopify_pending_delta', '!=', 0)->whereNotNull('shopify_inventory_item_id')
            ->where('updated_at', '<', now()->subMinutes(2))
            ->pluck('id')
            ->each(fn (int $id) => PushShopifyStock::dispatch($id));
    }
}
