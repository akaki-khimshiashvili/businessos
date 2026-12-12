<?php

use App\Enums\WebsiteTemplate;
use App\Models\ShopWebsite;
use App\Services\Website\ShopLogo;
use App\Services\Website\StorefrontBundle;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
| The shop's logo on its website: uploaded in the editor, cut to what is drawn, kept small, shown once saved.
*/

/** A transparent PNG with a dark mark in the middle and wide empty margins. */
function paddedLogo(): UploadedFile
{
    $image = imagecreatetruecolor(1600, 800);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    $ink = imagecolorallocatealpha($image, 20, 20, 20, 0);
    // Two marks with clear space between them, as in a wordmark.
    imagefilledrectangle($image, 400, 300, 599, 499, $ink);
    imagefilledrectangle($image, 1000, 300, 1199, 499, $ink);
    ob_start();
    imagepng($image);

    return UploadedFile::fake()->createWithContent('logo.png', (string) ob_get_clean());
}

beforeEach(function () {
    Storage::fake(config('filesystems.default'));
    config(['businessos.website.logo_upload' => true]);
});

it('trims the margins, keeps the logo small and shows it once saved', function () {
    [$owner, $shop] = ownerWithShop();
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]);

    $logo = $this->actingAs($owner)->post('/website/logo', ['logo' => paddedLogo()], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('tone', 'dark')->json();
    $path = ShopLogo::path($shop->id, $logo['id']);
    [$width, $height] = getimagesizefromstring((string) Storage::disk(config('filesystems.default'))->get($path));

    // The empty margins are gone: what is left has the mark's own 4:1 shape, within the bar's limits.
    expect([$width, $height])->toBe([640, 160]);
    $this->getJson("/storefront/{$website->subdomain}/catalog.json")->assertJsonPath('shop.logo', null);

    $save = fn (?array $value) => $this->actingAs($owner)->put('/website', ['template' => WebsiteTemplate::cases()[0]->value, 'logo' => $value]);
    $save(['id' => $logo['id']])->assertSessionHasNoErrors();

    $address = $this->getJson("/storefront/{$website->subdomain}/catalog.json")->json('shop.logo.image');
    expect($address)->toContain("/logo/{$logo['id']}");
    $this->get($address)->assertOk();

    $files = app(StorefrontBundle::class)->files($website->refresh());
    expect(array_filter(array_keys($files), fn (string $name): bool => str_starts_with($name, 'photos/')))->not->toBeEmpty();

    $save(null)->assertSessionHasNoErrors();

    Storage::disk(config('filesystems.default'))->assertMissing($path);
    expect($website->refresh()->logo())->toBeNull();
});

it('refuses files that are not pictures for a logo', function () {
    [$owner, $shop] = ownerWithShop();
    ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]);

    $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

    $this->actingAs($owner)->post('/website/logo', ['logo' => $svg], ['Accept' => 'application/json'])->assertStatus(422);
});

it("does not take another shop's logo", function () {
    [$owner, $shop] = ownerWithShop();
    [$other, $otherShop] = ownerWithShop();
    ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]);
    ShopWebsite::factory()->live()->create(['shop_id' => $otherShop->id]);

    $id = $this->actingAs($other)->post('/website/logo', ['logo' => paddedLogo()], ['Accept' => 'application/json'])->json('id');

    expect(inShop($shop, fn () => app(ShopLogo::class)->clean($shop->id, ['id' => $id])))->toBeNull();
});

it('takes no logo and shows none while logo uploading is switched off', function () {
    [$owner, $shop] = ownerWithShop();
    $saved = ['id' => fake()->uuid(), 'tone' => null];
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'settings' => ['logo' => $saved]]);
    config(['businessos.website.logo_upload' => false]);

    $this->actingAs($owner)->post('/website/logo', ['logo' => paddedLogo()], ['Accept' => 'application/json'])->assertNotFound();
    $this->getJson("/storefront/{$website->subdomain}/catalog.json")->assertJsonPath('shop.logo', null);
    $this->actingAs($owner)->put('/website', ['template' => WebsiteTemplate::cases()[0]->value, 'logo' => null])->assertSessionHasNoErrors();

    expect($website->refresh()->logo())->toBe($saved);
});
