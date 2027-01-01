<?php

/**
 * Opens a business's public booking page for the browser tests and builds its own website:
 * php booking.php open '{"shopId": 1}'. Prints {slug, html} as JSON after "@@".
 */

use App\Enums\WebsiteTemplate;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Services\Website\ClinicSiteBundle;
use App\Support\Tenancy\CurrentShop;

$app = require __DIR__.'/bootstrap.php';
$data = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
$shop = Shop::query()->findOrFail($data['shopId']);
$app->setLocale('ka');

$result = $app->make(CurrentShop::class)->runAs($shop, function () use ($app, $shop): array {
    $shop->update(['booking_slug' => $shop->booking_slug ?? "e2e-{$shop->id}", 'booking_page_enabled' => true]);
    $website = ShopWebsite::query()->where('shop_id', $shop->id)->first() ?? new ShopWebsite;
    $website->forceFill([...ShopWebsite::factory()->live()->raw(['shop_id' => $shop->id]), 'template' => WebsiteTemplate::Clinic, 'subdomain' => "e2e-site-{$shop->id}"])->save();

    return ['slug' => $shop->booking_slug, 'html' => $app->make(ClinicSiteBundle::class)->page($website->refresh())];
});

echo '@@'.json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
