<?php

use App\Models\ShopWebsite;
use Illuminate\Support\Facades\RateLimiter;

/*
| Shop website routes are public and outside the web group, so they carry their own security headers.
*/

it('sends security headers on the hosted page and the catalog, and frames only pages from the app itself', function () {
    [, $shop] = ownerWithShop();
    $website = inShop($shop, fn () => ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'host' => 'local']));

    $this->get("/s/{$website->subdomain}")->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN');

    $this->get("/storefront/{$website->subdomain}/catalog.json")->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertHeaderMissing('X-Frame-Options');
});

it('gives photos their own, higher limit', function () {
    $this->get('/storefront/nobody/images/1')->assertNotFound()->assertHeader('X-RateLimit-Limit', 1200);
    $this->get('/storefront/nobody/catalog.json')->assertNotFound()->assertHeader('X-RateLimit-Limit', 240);

    expect(RateLimiter::limiter('storefront-images'))->not->toBeNull();
});
