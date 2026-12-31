<?php

use App\Enums\WebsiteTemplate;
use App\Models\ShopWebsite;
use App\Services\Website\ClinicSiteBundle;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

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

/** Every inline script that runs carries the nonce the policy names. */
function expectScriptsAllowed(TestResponse $response): void
{
    $policy = (string) $response->headers->get('Content-Security-Policy');
    expect(preg_match("/script-src [^;]*'nonce-([^']+)'/", $policy, $nonce))->toBe(1)
        ->and(preg_match('/script-src [^;]*unsafe-inline/', $policy))->toBe(0);

    preg_match_all('/<script\b([^>]*)>/', (string) $response->getContent(), $scripts);
    $running = array_filter($scripts[1], fn (string $attributes): bool => ! str_contains($attributes, 'application/json'));
    expect($running)->not->toBeEmpty();

    foreach ($running as $attributes) {
        expect($attributes)->toContain('nonce="'.$nonce[1].'"');
    }
}

it('lets only its own scripts run on a hosted shop website', function () {
    [, $shop] = ownerWithShop();
    $website = inShop($shop, fn () => ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'host' => 'local']));

    expectScriptsAllowed($this->get("/s/{$website->subdomain}")->assertOk());
});

it('lets only its own scripts run on a hosted clinic website, and publishes no nonce to other hosts', function () {
    [, $shop] = bookingClinic();
    $website = inShop($shop, fn () => ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'host' => 'local', 'template' => WebsiteTemplate::Clinic]));

    expectScriptsAllowed($this->get("/s/{$website->subdomain}")->assertOk());
    expect(app(ClinicSiteBundle::class)->files($website)['index.html'])->not->toContain('nonce=');

    // The live catalog is a piece of HTML for the page: opened alone it can do nothing.
    $policy = $this->get("/storefront/{$website->subdomain}/clinic.html")->assertOk()->headers->get('Content-Security-Policy');
    expect($policy)->toContain("default-src 'none'")->toContain('sandbox');
});
