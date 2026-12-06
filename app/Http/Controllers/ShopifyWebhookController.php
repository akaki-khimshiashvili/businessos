<?php

namespace App\Http\Controllers;

use App\Jobs\SyncShopifyChange;
use App\Models\Scopes\ShopScope;
use App\Models\ShopifyStore;
use App\Services\Shopify\ShopifyClient;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Shopify's webhooks, signed with the app secret (nothing else identifies the caller).
 *
 * - app/uninstalled: the owner removed the app in Shopify; the store shows as broken until they connect again.
 * - shop/redact: the store asked for its data to be erased, so its connection is deleted.
 * - products/create|update|delete, inventory_levels/update: a change made in Shopify, applied in the background.
 * - customers/data_request, customers/redact: nothing to report or erase, because no Shopify customer data is stored
 *   (orders are not imported yet). Revisit when order sync arrives.
 */
class ShopifyWebhookController extends Controller
{
    public function __invoke(Request $request, ShopifyClient $shopify): Response
    {
        if (! $shopify->verifyWebhookHmac($request->getContent(), $request->header('X-Shopify-Hmac-Sha256'))) {
            return response('', 401);
        }

        $store = ShopifyStore::withoutGlobalScope(ShopScope::class)
            ->where('domain', mb_strtolower((string) $request->header('X-Shopify-Shop-Domain')))
            ->first();

        match ($request->header('X-Shopify-Topic')) {
            'app/uninstalled' => $store?->update([
                'status' => ShopifyStore::STATUS_ERROR,
                'last_error' => __('The BusinessOS app was removed in Shopify. Connect again to keep importing.'),
            ]),
            'shop/redact' => $store?->delete(),
            'products/create', 'products/update', 'products/delete', 'inventory_levels/update', 'orders/create', 'orders/updated', 'orders/cancelled' => $store !== null && $store->status !== ShopifyStore::STATUS_ERROR
                ? SyncShopifyChange::dispatch($store->id, (string) $request->header('X-Shopify-Topic'), [
                    'id' => $request->input('id'),
                    'admin_graphql_api_id' => $request->input('admin_graphql_api_id'),
                    'inventory_item_id' => $request->input('inventory_item_id'),
                ])
                : null,
            default => null,
        };

        return response('', 200);
    }
}
