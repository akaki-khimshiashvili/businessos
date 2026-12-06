<?php

use App\Models\ShopifyStore;
use App\Services\Shopify\ShopifyApiException;
use App\Services\Shopify\ShopifyClient;
use Illuminate\Support\Facades\Http;

/*
| Shopify's access tokens last an hour: the refresh token gets a new one before a call needs it.
*/

beforeEach(function () {
    config(['services.shopify.client_id' => 'sh-client', 'services.shopify.client_secret' => 'sh-secret']);
});

function expiringShopifyStore(array $attributes = []): ShopifyStore
{
    [, $shop] = ownerWithShop();

    return ShopifyStore::factory()->create([
        'shop_id' => $shop->id,
        'domain' => 'nino.myshopify.com',
        'access_token' => 'shpat_old',
        'refresh_token' => 'shprt_old',
        'access_token_expires_at' => now()->subMinute(),
        'refresh_token_expires_at' => now()->addDays(60),
        ...$attributes,
    ]);
}

it('renews an expired access token before calling the API and keeps the new refresh token', function () {
    $store = expiringShopifyStore();
    Http::fake([
        'nino.myshopify.com/admin/oauth/access_token' => Http::response(['access_token' => 'shpat_new', 'refresh_token' => 'shprt_new', 'expires_in' => 3600, 'refresh_token_expires_in' => 7776000, 'scope' => 'read_products']),
        'nino.myshopify.com/admin/api/*' => Http::response(['data' => ['shop' => ['name' => 'Nino', 'currencyCode' => 'GEL']]]),
    ]);

    app(ShopifyClient::class)->shopInfo($store);

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/admin/oauth/access_token')
        && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'shprt_old' && $request['client_secret'] === 'sh-secret');
    Http::assertSent(fn ($request) => str_contains($request->url(), '/graphql.json') && $request->header('X-Shopify-Access-Token') === ['shpat_new']);

    expect($store->fresh())
        ->access_token->toBe('shpat_new')
        ->refresh_token->toBe('shprt_new')
        ->access_token_expires_at->isAfter(now()->addMinutes(55))->toBeTrue();
});

it('does not renew a token that is still good', function () {
    $store = expiringShopifyStore(['access_token_expires_at' => now()->addMinutes(30)]);
    Http::fake(['nino.myshopify.com/admin/api/*' => Http::response(['data' => ['shop' => ['name' => 'Nino', 'currencyCode' => 'GEL']]])]);

    app(ShopifyClient::class)->shopInfo($store);

    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/admin/oauth/access_token'));
});

it('reports a dead refresh token as a login Shopify no longer accepts', function () {
    $store = expiringShopifyStore();
    Http::fake(['nino.myshopify.com/admin/oauth/access_token' => Http::response(['error' => 'invalid_request', 'error_description' => 'This request requires an active refresh_token'], 401)]);

    expect(fn () => app(ShopifyClient::class)->shopInfo($store))
        ->toThrow(fn (ShopifyApiException $exception) => expect($exception->isUnauthorized())->toBeTrue());

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/graphql.json'));
});
