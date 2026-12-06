<?php

namespace App\Jobs;

use App\Models\ProductVariant;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\ShopifyStore;
use App\Services\Catalog\CatalogTranslator;
use App\Services\Shopify\ShopifyApiException;
use App\Services\Shopify\ShopifyClient;
use App\Services\Shopify\ShopifyOrderImporter;
use App\Services\Shopify\ShopifyProductImporter;
use App\Services\Shopify\ShopifySync;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Applies one change Shopify announced by webhook: a product created, edited or deleted, a stock count that moved, or an order placed, changed or cancelled.
 * The data is read from Shopify again instead of trusted from the webhook body.
 */
class SyncShopifyChange implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  array{id?: int|string|null, admin_graphql_api_id?: string|null, inventory_item_id?: int|string|null}  $payload
     */
    public function __construct(public int $storeId, public string $topic, public array $payload) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [15, 60];
    }

    public function handle(ShopifyProductImporter $importer, ShopifyClient $shopify, CurrentShop $currentShop, ShopifyOrderImporter $orders): void
    {
        $store = ShopifyStore::withoutGlobalScope(ShopScope::class)->find($this->storeId);
        $shop = $store !== null ? Shop::query()->find($store->shop_id) : null;

        if ($store === null || $shop === null || $store->status === ShopifyStore::STATUS_ERROR) {
            return;
        }

        try {
            $currentShop->runAs($shop, fn () => ShopifySync::receiving(fn () => match ($this->topic) {
                'products/create', 'products/update' => $this->product($importer, $store),
                'products/delete' => $this->removed($importer, $store),
                'inventory_levels/update' => $this->inventory($importer, $shopify, $store),
                'orders/create', 'orders/updated', 'orders/cancelled' => $this->order($orders, $store),
                default => null,
            }));
        } catch (ShopifyApiException $exception) {
            if (! $exception->isUnauthorized()) {
                throw $exception;
            }

            $store->markFailed($exception);
        }
    }

    private function order(ShopifyOrderImporter $orders, ShopifyStore $store): void
    {
        $gid = $this->payload['admin_graphql_api_id'] ?? null;

        if (! is_string($gid) || ! str_starts_with($gid, 'gid://shopify/Order/')) {
            $id = $this->payload['id'] ?? null;
            $gid = $id !== null && $id !== '' ? "gid://shopify/Order/{$id}" : null;
        }

        if ($gid === null || ! $store->canReadOrders()) {
            return;
        }

        $node = $orders->fetchOrder($store, $gid);

        if ($node !== null) {
            $orders->importNode($store, $node);
        }
    }

    private function productGid(): ?string
    {
        $gid = $this->payload['admin_graphql_api_id'] ?? null;

        if (is_string($gid) && str_starts_with($gid, 'gid://shopify/Product/')) {
            return $gid;
        }

        $id = $this->payload['id'] ?? null;

        return $id !== null && $id !== '' ? "gid://shopify/Product/{$id}" : null;
    }

    private function product(ShopifyProductImporter $importer, ShopifyStore $store): void
    {
        $gid = $this->productGid();

        if ($gid === null) {
            return;
        }

        $this->importGid($importer, $store, $gid);
    }

    private function importGid(ShopifyProductImporter $importer, ShopifyStore $store, string $gid): void
    {
        $node = $importer->fetchProduct($store, $gid);

        if ($node === null) {
            $importer->markRemoved($store, $gid);

            return;
        }

        if ($importer->importNode($store, $node) && app(CatalogTranslator::class)->available()) {
            TranslateCatalog::dispatch($store->shop_id);
        }
    }

    private function removed(ShopifyProductImporter $importer, ShopifyStore $store): void
    {
        $gid = $this->productGid();

        if ($gid !== null) {
            $importer->markRemoved($store, $gid);
        }
    }

    private function inventory(ShopifyProductImporter $importer, ShopifyClient $shopify, ShopifyStore $store): void
    {
        $itemId = $this->payload['inventory_item_id'] ?? null;

        if ($itemId === null || $itemId === '') {
            return;
        }

        $item = (array) ($shopify->graphql($store, <<<'GRAPHQL'
            query ($id: ID!) {
                inventoryItem(id: $id) { id tracked variant { id inventoryQuantity product { id } } }
            }
            GRAPHQL, ['id' => "gid://shopify/InventoryItem/{$itemId}"])['inventoryItem'] ?? []);

        $variantNode = (array) ($item['variant'] ?? []);

        if (! is_string($variantNode['id'] ?? null) || ($item['tracked'] ?? true) === false) {
            return;
        }

        $variant = ProductVariant::query()->where('shopify_id', $variantNode['id'])->first();

        if ($variant === null) {
            $productId = $variantNode['product']['id'] ?? null;

            if (is_string($productId)) {
                $this->importGid($importer, $store, $productId);
            }

            return;
        }

        if (blank($variant->shopify_inventory_item_id)) {
            ProductVariant::query()->whereKey($variant->id)->update(['shopify_inventory_item_id' => (string) ($item['id'] ?? "gid://shopify/InventoryItem/{$itemId}")]);
        }

        ShopifySync::applyRemoteStock($variant->id, (int) ($variantNode['inventoryQuantity'] ?? 0));
    }
}
