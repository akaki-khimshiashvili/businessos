<?php

use App\Models\Product;
use App\Models\ShopifyStore;
use App\Models\ShopWebsite;
use App\Services\Shopify\ShopifySync;
use App\Services\Website\StorefrontCatalog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
| A shop with a Shopify store sells through it: the website builder is locked, a live website is taken offline when
| Shopify is connected, and product links point to the Shopify pages.
*/

it('locks the website page and shows where the shop is', function () {
    [$owner, $shop] = ownerWithShop();
    ShopifyStore::factory()->create(['shop_id' => $shop->id, 'name' => 'Nino Boutique', 'storefront_url' => 'https://ninos.ge']);
    inShop($shop, fn () => ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]));

    $this->actingAs($owner)->get('/website')->assertOk()->assertInertia(fn ($page) => $page
        ->component('Website/Index')
        ->where('website', null)
        ->where('canManage', false)
        ->where('shopify.name', 'Nino Boutique')
        ->where('shopify.url', 'https://ninos.ge'));
});

it('turns away every change to the website of a Shopify shop', function () {
    Queue::fake();
    [$owner, $shop] = ownerWithShop();
    ShopifyStore::factory()->create(['shop_id' => $shop->id]);
    $website = inShop($shop, fn () => ShopWebsite::factory()->create(['shop_id' => $shop->id, 'status' => ShopWebsite::DRAFT]));

    $this->actingAs($owner)->from('/website')->post('/website/publish')->assertRedirect('/website');
    $this->actingAs($owner)->from('/website')->put('/website/address', ['subdomain' => 'new-name'])->assertRedirect('/website');
    $this->actingAs($owner)->get('/website/studio')->assertRedirect('/website');
    $this->actingAs($owner)->postJson('/website/draft', [])->assertStatus(423);

    Queue::assertNothingPushed();
    expect($website->fresh()->status)->toBe(ShopWebsite::DRAFT)->and($website->fresh()->subdomain)->toBe($website->subdomain);
});

it('still lets the builder work for a shop without Shopify', function () {
    Queue::fake();
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => ShopWebsite::factory()->create(['shop_id' => $shop->id, 'status' => ShopWebsite::DRAFT]));

    $this->actingAs($owner)->post('/website/publish')->assertRedirect();

    expect(ShopWebsite::withoutGlobalScopes()->sole()->status)->toBe(ShopWebsite::PUBLISHING);
});

it('takes a live website offline when Shopify is connected', function () {
    Queue::fake();
    config(['services.shopify.client_id' => 'sh-client', 'services.shopify.client_secret' => 'sh-secret']);
    Http::fake([
        'nino.myshopify.com/admin/oauth/access_token' => Http::response(['access_token' => 'shpat_secret', 'scope' => 'read_products,write_orders', 'expires_in' => 3600, 'refresh_token' => 'shprt_refresh', 'refresh_token_expires_in' => 7776000]),
        'nino.myshopify.com/admin/api/*/graphql.json' => Http::sequence()
            ->push(['data' => ['shop' => ['name' => 'Nino Boutique', 'currencyCode' => 'GEL', 'primaryDomain' => ['url' => 'https://ninos.ge']]]])
            ->whenEmpty(Http::response(['data' => ['webhookSubscriptionCreate' => ['userErrors' => []]]])),
    ]);
    [$owner, $shop] = ownerWithShop();
    $website = inShop($shop, fn () => ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]));
    $params = ['code' => 'the-code', 'shop' => 'nino.myshopify.com', 'state' => 'abc', 'timestamp' => '1700000000'];
    ksort($params);
    $message = collect($params)->map(fn (string $value, string $key): string => "{$key}={$value}")->implode('&');
    $query = http_build_query([...$params, 'hmac' => hash_hmac('sha256', $message, 'sh-secret')]);

    $this->actingAs($owner)->withSession(['shopify.oauth_state' => ['state' => 'abc', 'domain' => 'nino.myshopify.com', 'shop' => $shop->id]])
        ->get('/settings/channels/shopify/callback?'.$query)
        ->assertRedirect('/settings/channels');

    expect($website->fresh()->status)->toBe(ShopWebsite::OFFLINE)
        ->and(ShopifyStore::withoutGlobalScopes()->sole()->storefront_url)->toBe('https://ninos.ge');
});

it('links products to their Shopify page when the shop has Shopify', function () {
    [, $shop] = ownerWithShop();
    ShopifyStore::factory()->create(['shop_id' => $shop->id, 'domain' => 'nino.myshopify.com', 'storefront_url' => 'https://ninos.ge']);
    $website = inShop($shop, fn () => ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]));
    [$linked, $local] = inShop($shop, fn () => ShopifySync::receiving(fn (): array => [
        Product::factory()->create(['shop_id' => $shop->id, 'shopify_id' => 'gid://shopify/Product/1', 'shopify_handle' => 'black-bag']),
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Red bag']),
    ]));

    expect(StorefrontCatalog::productUrl($website, $linked))->toBe('https://ninos.ge/products/black-bag')
        ->and(StorefrontCatalog::productUrl($website, $local))->toContain('/p/'.$local->id.'-');
});
