<?php

use App\Models\Product;
use App\Services\Catalog\ProductService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
| Lists show a small copy of each photo through a link that stays the same for a while, so browsers keep it.
*/

it('keeps the link for the hour, shrinks the thumbnail and leaves the original for downloads', function () {
    Storage::fake(config('filesystems.default'));
    [$owner, $shop] = ownerWithShop();
    $path = UploadedFile::fake()->image('dress.jpg', 1000, 800)->store('products/'.$shop->id, config('filesystems.default'));
    $product = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'image_path' => $path]));

    $this->travelTo(now()->startOfHour()->addMinutes(5));
    $thumb = ProductService::thumbUrl($product);
    $this->travel(40)->minutes();
    expect(ProductService::thumbUrl($product))->toBe($thumb);

    $small = $this->actingAs($owner)->get($thumb)->assertOk()->assertHeader('Content-Type', 'image/webp');
    expect($small->headers->get('Cache-Control'))->toContain('private')
        ->and(getimagesizefromstring($small->streamedContent())[0])->toBe(400);

    $original = $this->get(ProductService::imageUrl($product, download: true))->assertOk();
    expect(getimagesizefromstring($original->streamedContent())[0])->toBe(1000);
});
