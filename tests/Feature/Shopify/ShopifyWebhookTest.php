<?php

use App\Models\ShopifyStore;
use Illuminate\Testing\TestResponse;

/*
| Shopify's webhooks: signed with the app secret.
*/

beforeEach(function () {
    config(['services.shopify.client_secret' => 'sh-secret']);
});

/**
 * Posts a webhook signed like Shopify does.
 *
 * @param  array<string, mixed>  $payload
 */
function shopifyWebhook(string $topic, string $domain, array $payload = [], ?string $signature = null): TestResponse
{
    $body = json_encode($payload ?: ['id' => 1]);

    return test()->call('POST', '/webhooks/shopify', [], [], [], [
        'HTTP_X_SHOPIFY_HMAC_SHA256' => $signature ?? base64_encode(hash_hmac('sha256', $body, 'sh-secret', true)),
        'HTTP_X_SHOPIFY_TOPIC' => $topic,
        'HTTP_X_SHOPIFY_SHOP_DOMAIN' => $domain,
        'CONTENT_TYPE' => 'application/json',
    ], $body);
}

it('refuses a webhook with a bad signature', function () {
    ShopifyStore::factory()->create(['domain' => 'nino.myshopify.com']);

    shopifyWebhook('shop/redact', 'nino.myshopify.com', signature: 'forged')->assertUnauthorized();

    expect(ShopifyStore::withoutGlobalScopes()->count())->toBe(1);
});

it('marks the store broken when the app is removed in Shopify', function () {
    ShopifyStore::factory()->create(['domain' => 'nino.myshopify.com']);

    shopifyWebhook('app/uninstalled', 'nino.myshopify.com')->assertOk();

    $store = ShopifyStore::withoutGlobalScopes()->sole();
    expect($store->status)->toBe('error')->and($store->last_error)->toContain('removed in Shopify');
});

it('deletes the store on shop/redact', function () {
    ShopifyStore::factory()->create(['domain' => 'nino.myshopify.com']);

    shopifyWebhook('shop/redact', 'nino.myshopify.com')->assertOk();

    expect(ShopifyStore::withoutGlobalScopes()->count())->toBe(0);
});

it('answers the customer privacy topics and unknown ones without changing anything', function (string $topic) {
    ShopifyStore::factory()->create(['domain' => 'nino.myshopify.com']);

    shopifyWebhook($topic, 'nino.myshopify.com')->assertOk();

    expect(ShopifyStore::withoutGlobalScopes()->sole()->status)->toBe('active');
})->with(['customers/data_request', 'customers/redact', 'orders/paid']);
