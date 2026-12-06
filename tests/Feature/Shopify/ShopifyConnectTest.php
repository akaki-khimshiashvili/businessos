<?php

use App\Jobs\ImportShopifyProducts;
use App\Models\Product;
use App\Models\ShopifyStore;
use App\Services\Shopify\ShopifyClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Connecting a Shopify store with the OAuth approval, importing again, and disconnecting.
*/

beforeEach(function () {
    config(['services.shopify.client_id' => 'sh-client', 'services.shopify.client_secret' => 'sh-secret']);
});

/**
 * A callback query signed the way Shopify signs it.
 *
 * @param  array<string, string>  $params
 */
function shopifyCallbackQuery(array $params): string
{
    ksort($params);
    $message = collect($params)->map(fn (string $value, string $key): string => "{$key}={$value}")->implode('&');

    return http_build_query([...$params, 'hmac' => hash_hmac('sha256', $message, 'sh-secret')]);
}

it('reads the store address from what owners paste', function (string $input, ?string $expected) {
    expect(ShopifyClient::normalizeDomain($input))->toBe($expected);
})->with([
    ['nino', 'nino.myshopify.com'],
    ['Nino.myshopify.com', 'nino.myshopify.com'],
    ['  https://nino.myshopify.com/admin  ', 'nino.myshopify.com'],
    ['admin.shopify.com/store/nino', 'nino.myshopify.com'],
    ['https://admin.shopify.com/store/nino/products', 'nino.myshopify.com'],
    ['nino.ge', null],
    ['https://evil.com/nino.myshopify.com', null],
    ['', null],
    ['-bad.myshopify.com', null],
]);

it('sends the owner to Shopify’s approval page and remembers the state', function () {
    [$owner, $shop] = ownerWithShop();

    $response = $this->actingAs($owner)->post('/settings/channels/shopify/connect', ['store' => 'nino'], ['X-Inertia' => 'true']);

    $response->assertStatus(409);
    expect($response->headers->get('X-Inertia-Location'))
        ->toStartWith('https://nino.myshopify.com/admin/oauth/authorize?')
        ->toContain('client_id=sh-client')
        ->toContain('scope=read_products')
        ->toContain('redirect_uri=')
        ->not->toContain('grant_options');

    $session = session('shopify.oauth_state');
    expect($session)->toMatchArray(['domain' => 'nino.myshopify.com', 'shop' => $shop->id]);
});

it('refuses an address that is not a myshopify.com one', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post('/settings/channels/shopify/connect', ['store' => 'nino.ge'])
        ->assertSessionHasErrors('store');
});

it('does not connect when the server has no Shopify app keys', function () {
    config(['services.shopify.client_id' => null, 'services.shopify.client_secret' => null]);
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post('/settings/channels/shopify/connect', ['store' => 'nino'], ['X-Inertia' => 'true'])
        ->assertRedirect();

    expect(session('shopify.oauth_state'))->toBeNull();
});

it('asks to disconnect the current store before connecting another one', function () {
    [$owner, $shop] = ownerWithShop();
    ShopifyStore::factory()->create(['shop_id' => $shop->id, 'domain' => 'first.myshopify.com']);

    $this->actingAs($owner)->post('/settings/channels/shopify/connect', ['store' => 'second'])->assertRedirect();

    expect(session('shopify.oauth_state'))->toBeNull();
});

it('does not let staff connect, import or disconnect', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    $this->actingAs($staff)->post('/settings/channels/shopify/connect', ['store' => 'nino'])->assertForbidden();
    $this->actingAs($staff)->post('/settings/channels/shopify/import')->assertForbidden();
    $this->actingAs($staff)->delete('/settings/channels/shopify')->assertForbidden();
});

it('rejects a callback with the wrong state, the wrong store or a bad signature', function (string $case) {
    Queue::fake();
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    $params = ['code' => 'c', 'shop' => 'nino.myshopify.com', 'state' => 'abc', 'timestamp' => '1'];

    $query = match ($case) {
        'wrong state' => shopifyCallbackQuery([...$params, 'state' => 'other']),
        'wrong store' => shopifyCallbackQuery([...$params, 'shop' => 'evil.myshopify.com']),
        'bad signature' => http_build_query([...$params, 'hmac' => 'nope']),
    };

    $this->actingAs($owner)->withSession(['shopify.oauth_state' => ['state' => 'abc', 'domain' => 'nino.myshopify.com', 'shop' => $shop->id]])
        ->get('/settings/channels/shopify/callback?'.$query)
        ->assertRedirect('/settings/channels');

    expect(ShopifyStore::withoutGlobalScopes()->count())->toBe(0);
    Queue::assertNothingPushed();
})->with(['wrong state', 'wrong store', 'bad signature']);

it('connects the store, keeps the token encrypted, registers the uninstall webhook and starts the import', function () {
    Queue::fake();
    Http::fake([
        'nino.myshopify.com/admin/oauth/access_token' => Http::response(['access_token' => 'shpat_secret', 'scope' => 'read_products,write_products', 'expires_in' => 3600, 'refresh_token' => 'shprt_refresh', 'refresh_token_expires_in' => 7776000]),
        'nino.myshopify.com/admin/api/*/graphql.json' => Http::sequence()
            ->push(['data' => ['shop' => ['name' => 'Nino Boutique', 'currencyCode' => 'GEL']]])
            ->push(['data' => ['webhookSubscriptionCreate' => ['userErrors' => []]]]),
    ]);
    [$owner, $shop] = ownerWithShop();
    $query = shopifyCallbackQuery(['code' => 'the-code', 'shop' => 'nino.myshopify.com', 'state' => 'abc', 'timestamp' => '1700000000']);

    $this->actingAs($owner)->withSession(['shopify.oauth_state' => ['state' => 'abc', 'domain' => 'nino.myshopify.com', 'shop' => $shop->id]])
        ->get('/settings/channels/shopify/callback?'.$query)
        ->assertRedirect('/settings/channels');

    $store = ShopifyStore::withoutGlobalScopes()->sole();

    expect($store)
        ->shop_id->toBe($shop->id)
        ->connected_by->toBe($owner->id)
        ->domain->toBe('nino.myshopify.com')
        ->name->toBe('Nino Boutique')
        ->currency->toBe('GEL')
        ->access_token->toBe('shpat_secret')
        ->scopes->toBe('read_products,write_products')
        ->status->toBe('importing');
    expect(DB::table('shopify_stores')->value('access_token'))->not->toContain('shpat_secret');
    expect(ShopifyStore::withoutGlobalScopes()->sole())
        ->refresh_token->toBe('shprt_refresh')
        ->access_token_expires_at->isFuture()->toBeTrue()
        ->refresh_token_expires_at->isAfter(now()->addDays(89))->toBeTrue();
    expect(DB::table('shopify_stores')->value('refresh_token'))->not->toContain('shprt_refresh');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/admin/oauth/access_token') && $request['expiring'] == 1 && $request['code'] !== null);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'graphql.json')
        && $request->hasHeader('X-Shopify-Access-Token', 'shpat_secret')
        && str_contains((string) $request['query'], 'APP_UNINSTALLED')
        && str_ends_with((string) $request['variables']->callbackUrl, '/webhooks/shopify'));
    Queue::assertPushed(ImportShopifyProducts::class, fn (ImportShopifyProducts $job): bool => $job->storeId === $store->id);
});

it('reports a cancelled approval', function () {
    Queue::fake();
    [$owner, $shop] = ownerWithShop();
    $query = shopifyCallbackQuery(['shop' => 'nino.myshopify.com', 'state' => 'abc', 'timestamp' => '1']);

    $this->actingAs($owner)->withSession(['shopify.oauth_state' => ['state' => 'abc', 'domain' => 'nino.myshopify.com', 'shop' => $shop->id]])
        ->get('/settings/channels/shopify/callback?'.$query)
        ->assertRedirect('/settings/channels');

    expect(ShopifyStore::withoutGlobalScopes()->count())->toBe(0);
});

it('imports again on request', function () {
    Queue::fake();
    [$owner, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id]);

    $this->actingAs($owner)->post('/settings/channels/shopify/import')->assertRedirect();

    expect($store->fresh()->status)->toBe('importing');
    Queue::assertPushed(ImportShopifyProducts::class);
});

it('disconnects: revokes access, forgets the store and keeps the products', function () {
    Http::fake(['*' => Http::response([], 200)]);
    [$owner, $shop] = ownerWithShop();
    ShopifyStore::factory()->create(['shop_id' => $shop->id, 'domain' => 'nino.myshopify.com']);
    $product = Product::factory()->create(['shop_id' => $shop->id, 'shopify_id' => 'gid://shopify/Product/1']);

    $this->actingAs($owner)->delete('/settings/channels/shopify')->assertRedirect();

    expect(ShopifyStore::withoutGlobalScopes()->count())->toBe(0)
        ->and(Product::withoutGlobalScopes()->find($product->id))->not->toBeNull();
    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && $request->url() === 'https://nino.myshopify.com/admin/api_permissions/current.json');
});

it('shows the Shopify card on the Connected accounts page', function () {
    [$owner, $shop] = ownerWithShop();
    ShopifyStore::factory()->create(['shop_id' => $shop->id, 'name' => 'Nino Boutique']);

    $this->actingAs($owner)->get('/settings/channels')->assertInertia(fn (Assert $page) => $page
        ->where('shopify.configured', true)
        ->where('shopify.store.name', 'Nino Boutique'));
});
