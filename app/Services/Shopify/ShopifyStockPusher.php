<?php

namespace App\Services\Shopify;

use App\Models\ProductVariant;
use App\Models\Scopes\ShopScope;
use App\Models\ShopifyStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells Shopify how a variant's stock changed here. Only changes (deltas) are sent, never totals, so a sale made in
 * Shopify at the same moment is not overwritten. The changes wait on the variant (shopify_pending_delta) until they
 * are sent; a failed send puts them back.
 */
class ShopifyStockPusher
{
    public function __construct(private ShopifyClient $shopify) {}

    /**
     * Sends the variant's waiting change. Returns false when it could not run right now (another send holds the
     * variant); throws when Shopify refused, with the change put back so a retry sends it.
     *
     * @throws ShopifyApiException
     */
    public function push(int $variantId): bool
    {
        $variant = ProductVariant::withoutGlobalScopes()->find($variantId);
        $store = $variant !== null ? ShopifyStore::withoutGlobalScope(ShopScope::class)->where('shop_id', $variant->shop_id)->first() : null;

        if ($variant === null || $store === null || $store->status === ShopifyStore::STATUS_ERROR || blank($variant->shopify_inventory_item_id)) {
            return true;
        }

        if (blank($store->location_id)) {
            $this->shopify->locateStockLocation($store);

            if (blank($store->location_id)) {
                return true;
            }
        }

        $lock = Cache::lock(ShopifySync::pushLockKey($variantId), 120);

        if (! $lock->get()) {
            return false;
        }

        try {
            $delta = DB::transaction(function () use ($variantId): int {
                $locked = ProductVariant::withoutGlobalScopes()->lockForUpdate()->find($variantId);
                $waiting = (int) $locked?->shopify_pending_delta;

                if ($waiting !== 0) {
                    ProductVariant::withoutGlobalScopes()->whereKey($variantId)->update(['shopify_pending_delta' => 0]);
                }

                return $waiting;
            });

            if ($delta === 0) {
                return true;
            }

            try {
                $this->adjust($store, (string) $variant->shopify_inventory_item_id, $delta);
            } catch (Throwable $exception) {
                ProductVariant::withoutGlobalScopes()->whereKey($variantId)->increment('shopify_pending_delta', $delta);

                throw $exception;
            }
        } finally {
            $lock->release();
        }

        return true;
    }

    /**
     * The location to change the item's stock at: one where the item is actually stocked (Shopify accepts a change at
     * any location and silently starts a separate count there), the store's own location when it is one of them.
     *
     * @throws ShopifyApiException
     */
    private function locationFor(ShopifyStore $store, string $inventoryItemId): string
    {
        $levels = $this->shopify->graphql($store, 'query ($id: ID!) { inventoryItem(id: $id) { inventoryLevels(first: 20) { nodes { location { id } } } } }', ['id' => $inventoryItemId])['inventoryItem']['inventoryLevels']['nodes'] ?? [];
        $stockedAt = array_values(array_filter(array_map(fn (mixed $level): ?string => is_array($level) ? ($level['location']['id'] ?? null) : null, (array) $levels)));

        if ($stockedAt === [] || in_array($store->location_id, $stockedAt, true)) {
            return (string) $store->location_id;
        }

        return (string) $stockedAt[0];
    }

    /**
     * @throws ShopifyApiException
     */
    private function adjust(ShopifyStore $store, string $inventoryItemId, int $delta): void
    {
        $locationId = $this->locationFor($store, $inventoryItemId);
        $data = $this->shopify->graphql($store, <<<'GRAPHQL'
            mutation ($input: InventoryAdjustQuantitiesInput!, $key: String!) {
                inventoryAdjustQuantities(input: $input) @idempotent(key: $key) {
                    userErrors { field message }
                }
            }
            GRAPHQL, [
            'key' => (string) Str::uuid(),
            'input' => [
                'name' => 'available',
                'reason' => 'correction',
                'changes' => [['inventoryItemId' => $inventoryItemId, 'locationId' => $locationId, 'delta' => $delta, 'changeFromQuantity' => null]],
            ],
        ]);

        $errors = $data['inventoryAdjustQuantities']['userErrors'] ?? [];

        if ($errors !== []) {
            throw new ShopifyApiException('Shopify did not accept the stock change: '.mb_strimwidth((string) ($errors[0]['message'] ?? json_encode($errors)), 0, 200, '…'), 422);
        }
    }
}
