<?php

use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Services\Website\ProductPhotos;
use App\Services\Website\StorefrontBundle;
use Illuminate\Support\Facades\Storage;

/*
| What keeps shop websites fast and steady: photos in the sizes pages draw them, and the template's colors in the page
| itself (so the first paint never flashes another look).
*/

function shopWithPhoto(): array
{
    Storage::fake(config('filesystems.default'));

    $shop = Shop::factory()->create();
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'subdomain' => 'photo-shop', 'template' => 'stride']);

    $image = imagecreatetruecolor(2000, 1500);
    imagefill($image, 0, 0, imagecolorallocate($image, 200, 80, 40));
    ob_start();
    imagejpeg($image);
    Storage::disk(config('filesystems.default'))->put('products/'.$shop->id.'/photo.jpg', (string) ob_get_clean());

    $product = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'image_path' => 'products/'.$shop->id.'/photo.jpg']));

    return [$shop, $website, $product];
}

it('serves product photos at the width a page asks for, as WebP, and keeps them', function () {
    [, , $product] = shopWithPhoto();

    $response = $this->get("/storefront/photo-shop/images/{$product->id}?w=400")->assertOk();

    $size = getimagesizefromstring($response->streamedContent());
    expect($size[0])->toBe(400)->and($size[1])->toBe(300)->and($size['mime'])->toBe('image/webp');
    expect(Storage::disk(config('filesystems.default'))->allFiles('storefront-photos'))->toHaveCount(1);
});

it('sends the uploaded photo for widths it does not make', function () {
    [, , $product] = shopWithPhoto();

    $response = $this->get("/storefront/photo-shop/images/{$product->id}?w=333")->assertOk();

    expect(getimagesizefromstring($response->streamedContent())[0])->toBe(2000);
});

it('gives each photo a srcset of the sizes in the catalog', function () {
    [, , $product] = shopWithPhoto();

    $item = collect($this->getJson('/storefront/photo-shop/catalog.json')->json('products'))->firstWhere('id', $product->id);

    expect($item['image'])->toContain('w=1200')
        ->and($item['srcset'])->toContain('w=400')->toContain(' 400w')->toContain(' 800w')->toContain(' 1200w');
});

it('removes the made sizes when the photo goes', function () {
    [, , $product] = shopWithPhoto();
    app(ProductPhotos::class)->resized($product->image_path, 800);

    app(ProductPhotos::class)->forget($product->image_path);

    expect(Storage::disk(config('filesystems.default'))->allFiles('storefront-photos'))->toBe([]);
});

it('writes the template colors into the page head, for light and dark', function () {
    shopWithPhoto();

    $this->withoutVite()->get('/s/photo-shop')->assertOk()
        ->assertSee(StorefrontBundle::templateStyle('stride'), false)
        ->assertSee('--accent:#ff4f1f', false)
        ->assertSee(':root[data-theme=dark]', false)
        ->assertSee('<meta name="theme-color" content="#f2f2ef"', false);
});

it('writes the owner’s style into the page head, with readable text on the accent and an always-dark choice', function () {
    [, $website] = shopWithPhoto();
    $website->update(['host' => 'local', 'settings' => ['look' => ['accent' => '#1f2f55', 'corners' => 'sharp', 'theme' => 'dark']]]);
    $lifted = StorefrontBundle::accentColors('#1f2f55', true);

    $content = $this->withoutVite()->get('/s/photo-shop')->assertOk()->getContent();

    // A deep navy: white text on it; on the dark page it is lifted toward white so it still stands out.
    expect($content)->toContain('--accent:#1f2f55;--accent-ink:#ffffff')
        ->toContain('--accent:'.$lifted['accent'].';--accent-ink:'.$lifted['accentInk'])
        ->toContain('--radius:0px;--button-radius:0px')
        // Settled on dark before the first paint, whatever the buyer's system prefers.
        ->toContain('var shop = "dark";')
        ->and($lifted['accent'])->not->toBe('#1f2f55')
        ->and(StorefrontBundle::accentColors('#f2c94c', false)['accentInk'])->toBe('#141414');
});

it('writes the owner’s type choices into the page head: a condensed face in capitals, wide, with serif body text', function () {
    [, $website] = shopWithPhoto();
    $website->update(['host' => 'local', 'settings' => ['look' => ['titleFont' => 'condensed', 'titleCase' => 'upper', 'titleSpacing' => 'wide', 'bodyFont' => 'serif', 'textSize' => 'large']]]);

    $content = $this->withoutVite()->get('/s/photo-shop')->assertOk()->getContent();

    expect($content)->toContain('--display-font:var(--font-condensed);--display-stretch:72%;--display-transform:uppercase;--display-tracking:0.04em;--body-font:var(--font-serif);--text-scale:1.0625')
        ->and($website->refresh()->look())->toMatchArray(['titleFont' => 'condensed', 'titleCase' => 'upper', 'bodyFont' => 'serif']);
});

it('loads only the fonts a website uses, and takes any font of the list (Latin ones fall back to a Georgian face)', function () {
    [, $website] = shopWithPhoto();
    $website->update(['host' => 'local', 'settings' => ['look' => ['titleFont' => 'playfair-display', 'bodyFont' => 'manrope']]]);

    $content = $this->withoutVite()->get('/s/photo-shop')->assertOk()->getContent();
    $fonts = StorefrontBundle::fonts();

    expect($content)->toContain('--display-font:'.$fonts['playfair-display']['stack'])
        ->toContain('--body-font:'.$fonts['manrope']['stack'])
        ->and($fonts['playfair-display']['stack'])->toContain('Noto Serif Georgian')
        ->and($fonts['manrope']['stack'])->toContain('Noto Sans Georgian')
        ->and(collect($fonts)->where('georgian', true)->keys()->all())->toContain('google-sans', 'serif', 'condensed');

    // Each chosen font's stylesheet is linked; the others are not.
    expect(StorefrontBundle::fontStylesheets('stride', ['titleFont' => 'playfair-display', 'bodyFont' => 'manrope']))->toHaveCount(2)
        ->and(StorefrontBundle::fontStylesheets('stride'))->toBe([]);
});

it('refuses a font that is not in the list', function () {
    [$owner, $shop] = ownerWithShop();
    ShopWebsite::factory()->create(['shop_id' => $shop->id]);

    $this->actingAs($owner)->put('/website', ['template' => 'market', 'look' => ['titleFont' => 'comic-sans']])->assertSessionHasErrors('look.titleFont');
});
