<?php

use App\Models\Product;
use App\Models\ShopWebsite;
use App\Services\Website\HeroPhotos;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
| The photos the owner chooses and frames for the top of the home page.
*/

beforeEach(fn () => Storage::fake(config('filesystems.default')));

it('cuts the framed part out of an uploaded photo and keeps it for the shop', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => ShopWebsite::factory()->create(['shop_id' => $shop->id]));

    $response = $this->actingAs($owner)->post('/website/hero-photos', [
        'photo' => UploadedFile::fake()->image('wide.jpg', 1600, 900),
        'crop' => ['x' => 0.25, 'y' => 0, 'width' => 0.3, 'height' => 1],
    ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('product', null);

    $path = HeroPhotos::path($shop->id, $response->json('id'));
    Storage::disk(config('filesystems.default'))->assertExists($path);
    [$width, $height] = getimagesizefromstring(Storage::disk(config('filesystems.default'))->get($path));
    expect($width)->toBe(480)->and($height)->toBe(900);

    $this->actingAs($owner)->get($response->json('image'))->assertOk();
});

it('frames a product photo and leads to that product', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => ShopWebsite::factory()->create(['shop_id' => $shop->id]));
    $path = UploadedFile::fake()->image('dress.jpg', 800, 1000)->store('products', config('filesystems.default'));
    $product = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'image_path' => $path]));

    $this->actingAs($owner)->postJson('/website/hero-photos', [
        'product' => $product->id,
        'crop' => ['x' => 0, 'y' => 0, 'width' => 1, 'height' => 0.8],
    ])->assertOk()->assertJsonPath('product', $product->id);
});

it('shows the chosen photos on the website, removes the ones taken out, and keeps others’ photos out', function () {
    [$owner, $shop] = ownerWithShop();
    $website = inShop($shop, fn () => ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]));
    $product = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id]));
    $upload = fn () => $this->actingAs($owner)->post('/website/hero-photos', [
        'photo' => UploadedFile::fake()->image('a.jpg', 600, 800),
        'crop' => ['x' => 0, 'y' => 0, 'width' => 1, 'height' => 1],
    ], ['Accept' => 'application/json'])->json('id');
    [$first, $second] = [$upload(), $upload()];

    $this->actingAs($owner)->put('/website', [
        'template' => 'atelier',
        'hero_photos' => [['id' => $first, 'product' => $product->id], ['id' => $second, 'product' => null], ['id' => (string) Str::uuid(), 'product' => null]],
    ])->assertSessionHasNoErrors();

    expect($website->refresh()->heroPhotos())->toBe([['id' => $first, 'product' => $product->id], ['id' => $second, 'product' => null]]);
    $this->getJson("/storefront/{$website->subdomain}/catalog.json")
        ->assertJsonCount(2, 'heroPhotos')
        ->assertJsonPath('heroPhotos.0.product', $product->id);
    $this->get("/storefront/{$website->subdomain}/hero/{$first}?w=400")->assertOk();

    $this->actingAs($owner)->put('/website', ['template' => 'atelier', 'hero_photos' => [['id' => $second, 'product' => null]]])->assertSessionHasNoErrors();
    Storage::disk(config('filesystems.default'))->assertMissing(HeroPhotos::path($shop->id, $first));
    $this->get("/storefront/{$website->subdomain}/hero/{$first}")->assertNotFound();
});

it('refuses files that are not photos and keeps staff from adding photos', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => ShopWebsite::factory()->create(['shop_id' => $shop->id]));

    $this->actingAs($owner)->post('/website/hero-photos', [
        'photo' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'),
        'crop' => ['x' => 0, 'y' => 0, 'width' => 1, 'height' => 1],
    ], ['Accept' => 'application/json'])->assertUnprocessable();

    $this->actingAs(staffOf($shop))->postJson('/website/hero-photos', [
        'photo' => UploadedFile::fake()->image('a.jpg'),
        'crop' => ['x' => 0, 'y' => 0, 'width' => 1, 'height' => 1],
    ])->assertForbidden();
});
