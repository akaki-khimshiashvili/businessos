<?php

namespace App\Http\Controllers;

use App\Jobs\ImportShopifyProducts;
use App\Jobs\PushShopifyProduct;
use App\Jobs\SyncShopifyNow;
use App\Models\Product;
use App\Models\Scopes\ShopScope;
use App\Models\ShopifyStore;
use App\Models\ShopWebsite;
use App\Services\Shopify\ShopifyApiException;
use App\Services\Shopify\ShopifyClient;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Connecting the shop's Shopify store: the owner approves the app in Shopify, and the store's products are imported.
 * Only the owner connects, imports and disconnects.
 */
class ShopifyStoreController extends Controller
{
    private const STATE_KEY = 'shopify.oauth_state';

    public function __construct(private CurrentShop $currentShop, private ShopifyClient $shopify) {}

    /**
     * Off to Shopify's approval page for the store the owner named.
     */
    public function connect(Request $request): HttpResponse
    {
        Gate::authorize('update', $this->currentShop->get());

        $input = $request->validate(['store' => ['required', 'string', 'max:255']])['store'];
        $domain = ShopifyClient::normalizeDomain($input);

        if ($domain === null) {
            throw ValidationException::withMessages(['store' => __('Enter your store’s myshopify.com address, e.g. nino.myshopify.com.')]);
        }

        if (! $this->shopify->isConfigured()) {
            Inertia::flash('error', __('Connecting is not set up on this server yet.'));

            return back();
        }

        $current = ShopifyStore::query()->first();

        if ($current !== null && $current->domain !== $domain) {
            Inertia::flash('error', __(':name is already connected. Disconnect it first to connect another Shopify store.', ['name' => $current->name]));

            return back();
        }

        $state = Str::random(40);
        $request->session()->put(self::STATE_KEY, ['state' => $state, 'domain' => $domain, 'shop' => $this->currentShop->id()]);

        return Inertia::location($this->shopify->authorizeUrl($domain, route('settings.shopify.callback'), $state));
    }

    /**
     * Shopify sends the owner back here, signed, with a one-time code.
     */
    public function callback(Request $request): RedirectResponse
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        $expected = $request->session()->pull(self::STATE_KEY);

        if (! is_array($expected)
            || $expected['shop'] !== $shop?->id
            || ! hash_equals((string) $expected['state'], (string) $request->query('state'))
            || ! hash_equals((string) $expected['domain'], (string) $request->query('shop'))
            || ! $this->shopify->verifyCallbackHmac($request->query())) {
            Inertia::flash('error', __('The login could not be confirmed. Please try again.'));

            return redirect()->route('settings.channels');
        }

        $code = $request->query('code');

        if (! is_string($code) || $code === '') {
            Inertia::flash('error', __('Connecting was cancelled.'));

            return redirect()->route('settings.channels');
        }

        $domain = (string) $expected['domain'];

        try {
            $token = $this->shopify->exchangeCode($domain, $code);
            $draft = new ShopifyStore(['domain' => $domain, 'access_token' => $token['access_token']]);
            $info = $this->shopify->shopInfo($draft);
        } catch (ShopifyApiException $exception) {
            Log::warning('Shopify connect failed', ['shop' => $shop->id, 'domain' => $domain, 'error' => $exception->getMessage()]);
            Inertia::flash('error', __('Shopify did not allow the connection: :reason', ['reason' => $exception->getMessage()]));

            return redirect()->route('settings.channels');
        }

        // A store belongs to one shop: whoever proves access to it in Shopify takes it over.
        ShopifyStore::query()->where('domain', '!=', $domain)->delete();
        $store = ShopifyStore::withoutGlobalScope(ShopScope::class)->updateOrCreate(
            ['domain' => $domain],
            [
                'shop_id' => $shop->id,
                'connected_by' => $request->user()?->id,
                'name' => mb_substr($info['name'], 0, 160),
                'currency' => $info['currencyCode'],
                'access_token' => $token['access_token'],
                'refresh_token' => $token['refresh_token'],
                'access_token_expires_at' => $token['access_token_expires_at'],
                'refresh_token_expires_at' => $token['refresh_token_expires_at'],
                'scopes' => $token['scope'],
                'storefront_url' => $info['url'],
                'status' => ShopifyStore::STATUS_IMPORTING,
                'last_error' => null,
                'import_total' => null,
                'import_done' => 0,
            ],
        );

        $this->shopify->registerWebhooks($store, route('webhooks.shopify'));
        ImportShopifyProducts::dispatch($store->id);

        $website = ShopWebsite::query()->whereIn('status', [ShopWebsite::LIVE, ShopWebsite::PUBLISHING])->first();

        if ($website !== null) {
            $website->update(['status' => ShopWebsite::OFFLINE]);
            Inertia::flash('success', __('Shopify connected. Your products are being imported — this can take a few minutes. Your BusinessOS website was taken offline: your Shopify store is your website now.'));
        } else {
            Inertia::flash('success', __('Shopify connected. Your products are being imported — this can take a few minutes.'));
        }

        return redirect()->route('settings.channels');
    }

    /**
     * Imports again: new products arrive, existing ones are brought up to date.
     */
    public function import(): RedirectResponse
    {
        Gate::authorize('update', $this->currentShop->get());

        $store = ShopifyStore::query()->first();

        if ($store === null) {
            return back();
        }

        $store->update(['status' => ShopifyStore::STATUS_IMPORTING, 'last_error' => null, 'import_total' => null, 'import_done' => 0]);
        ImportShopifyProducts::dispatch($store->id);
        Inertia::flash('success', __('Importing your Shopify products — this can take a few minutes.'));

        return back();
    }

    /**
     * Sends the products made here before Shopify was connected (on sale, not in Shopify yet) to Shopify.
     */
    public function pushAll(): RedirectResponse
    {
        Gate::authorize('update', $this->currentShop->get());

        $store = ShopifyStore::query()->first();

        if ($store === null || $store->status === ShopifyStore::STATUS_ERROR) {
            return back();
        }

        $ids = Product::query()->whereNull('shopify_id')->where('is_active', true)->orderBy('id')->pluck('id');

        foreach ($ids as $position => $id) {
            PushShopifyProduct::dispatch($id)->delay(now()->addSeconds($position * 2));
        }

        Inertia::flash('success', trans_choice('{1} Sending 1 product to Shopify…|[2,*] Sending :count products to Shopify…', $ids->count(), ['count' => $ids->count()]));

        return back();
    }

    /**
     * The manual "Sync with Shopify" button: send what is waiting, then read everything from Shopify.
     */
    public function syncNow(): RedirectResponse
    {
        Gate::authorize('update', $this->currentShop->get());

        $store = ShopifyStore::query()->first();

        if ($store === null || $store->status === ShopifyStore::STATUS_ERROR) {
            return back();
        }

        if ($store->status !== ShopifyStore::STATUS_IMPORTING) {
            $store->update(['status' => ShopifyStore::STATUS_IMPORTING, 'last_error' => null, 'import_total' => null, 'import_done' => 0]);
            SyncShopifyNow::dispatch($store->id);
        }

        Inertia::flash('success', __('Syncing with Shopify…'));

        return back();
    }

    /**
     * Disconnects the store. Imported products stay.
     */
    public function destroy(): RedirectResponse
    {
        Gate::authorize('update', $this->currentShop->get());

        $store = ShopifyStore::query()->first();

        if ($store === null) {
            return back();
        }

        $this->shopify->revoke($store);
        $store->delete();
        Inertia::flash('success', __(':name disconnected. Imported products stay in your catalog.', ['name' => $store->name]));

        return back();
    }
}
