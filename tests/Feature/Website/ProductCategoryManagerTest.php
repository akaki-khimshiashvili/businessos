<?php

use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Services\Catalog\CategoryPhotos;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The Categories page (from Products): sorting products into categories when the owner asks, and making, renaming,
| ordering and removing categories by hand. The website's shelves follow.
*/

function clothingProducts(Shop $shop): array
{
    $shop->update(['settings' => ['type' => 'clothing']]);

    return inShop($shop, fn () => [
        'dress' => Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი საღამოს კაბა', 'category' => null]),
        'bag' => Product::factory()->create(['shop_id' => $shop->id, 'name' => 'ტყავის ჩანთა', 'category' => null]),
        'mystery' => Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Something', 'category' => null]),
        'kept' => Product::factory()->create(['shop_id' => $shop->id, 'name' => 'ლინის მაისური', 'category' => 'ზაფხული']),
    ]);
}

it('offers the categories button on the products page, and the page itself', function () {
    [$owner, $shop] = ownerWithShop();
    clothingProducts($shop);

    $this->actingAs($owner)->get('/products')->assertInertia(fn ($page) => $page->where('hasCategories', true)->where('canManageCategories', true));

    $this->actingAs($owner)->get('/products/categories')->assertInertia(fn ($page) => $page
        ->component('Products/Categories')
        ->where('categories', [['name' => 'ზაფხული', 'count' => 1, 'nameEn' => null, 'photo' => ['source' => 'auto', 'productId' => null, 'url' => null]]])
        ->has('products', 4)
        ->where('canAutoSort', true));
});

it('sorts only uncategorized products, and only when the owner asks', function () {
    [$owner, $shop] = ownerWithShop();
    $products = clothingProducts($shop);

    $this->actingAs($owner)->post('/products/categories/sort')->assertRedirect();

    $categories = inShop($shop, fn () => Product::query()->pluck('category', 'id'));
    expect($categories[$products['dress']->id])->toBe(__('Dresses'))
        ->and($categories[$products['bag']->id])->toBe(__('Bags'))
        ->and($categories[$products['mystery']->id])->toBeNull()
        ->and($categories[$products['kept']->id])->toBe('ზაფხული');
});

it('makes a category from the products the owner picks', function () {
    [$owner, $shop] = ownerWithShop();
    $products = clothingProducts($shop);

    $this->actingAs($owner)->post('/products/categories', ['name' => '  ახალი   კოლექცია ', 'product_ids' => [$products['dress']->id, $products['bag']->id]])->assertSessionHasNoErrors();

    expect($products['dress']->refresh()->category)->toBe('ახალი კოლექცია')
        ->and($products['bag']->refresh()->category)->toBe('ახალი კოლექცია')
        ->and($shop->refresh()->settings['category_order'])->toBe(['ახალი კოლექცია']);
});

it('renames a category on all its products and changes which products are in it', function () {
    [$owner, $shop] = ownerWithShop();
    $products = clothingProducts($shop);
    $products['dress']->update(['category' => 'ზაფხული']);

    $this->actingAs($owner)->put('/products/categories', [
        'original' => 'ზაფხული',
        'name' => 'ზაფხულის კოლექცია',
        'product_ids' => [$products['kept']->id, $products['bag']->id],
    ])->assertSessionHasNoErrors();

    expect($products['kept']->refresh()->category)->toBe('ზაფხულის კოლექცია')
        ->and($products['bag']->refresh()->category)->toBe('ზაფხულის კოლექცია')
        ->and($products['dress']->refresh()->category)->toBeNull();
});

it('removes a category but keeps its products', function () {
    [$owner, $shop] = ownerWithShop();
    $products = clothingProducts($shop);

    $this->actingAs($owner)->delete('/products/categories', ['name' => 'ზაფხული'])->assertRedirect();

    expect($products['kept']->refresh())->not->toBeNull()->category->toBeNull();
});

it('puts the website shelves in the order the owner chose', function () {
    [$owner, $shop] = ownerWithShop();
    $products = clothingProducts($shop);
    $products['dress']->update(['category' => 'კაბები']);
    $products['bag']->update(['category' => 'ჩანთები']);
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]);

    $this->actingAs($owner)->put('/products/categories/order', ['names' => ['ჩანთები', 'ზაფხული', 'კაბები']])->assertSessionHasNoErrors();

    $shelves = collect($this->getJson("/storefront/{$website->subdomain}/catalog.json")->json('categories'))->pluck('name')->all();
    expect($shelves)->toBe(['ჩანთები', 'ზაფხული', 'კაბები']);
});

it('refuses products of another shop and categories that do not exist', function () {
    [$owner, $shop] = ownerWithShop();
    clothingProducts($shop);
    $other = Shop::factory()->create();
    $foreign = inShop($other, fn () => Product::factory()->create(['shop_id' => $other->id]));

    $this->actingAs($owner)->post('/products/categories', ['name' => 'X', 'product_ids' => [$foreign->id]])->assertSessionHasErrors('product_ids.0');
    $this->actingAs($owner)->put('/products/categories/order', ['names' => ['nobody-uses-this']])->assertSessionHasErrors('names.0');
    expect($foreign->refresh()->category)->not->toBe('X');
});

it('lets the team shelve products, since they add them too', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    $this->actingAs($staff)->get('/products/categories')->assertOk();
});

it('sends visitors who are not signed in to sign in', function () {
    $this->get('/products/categories')->assertRedirect();
    $this->post('/products/categories/sort')->assertRedirect();
});

it('keeps an uploaded category photo, shows it on the website, and removes it with the category', function () {
    Storage::fake(config('filesystems.default'));
    [$owner, $shop] = ownerWithShop();
    $products = clothingProducts($shop);
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]);

    // The picked ids travel as one text beside a file.
    $this->actingAs($owner)->post('/products/categories', [
        '_method' => 'put', 'original' => 'ზაფხული', 'name' => 'ზაფხული',
        'product_ids' => $products['kept']->id.','.$products['bag']->id,
        'photo_source' => 'upload', 'photo' => UploadedFile::fake()->image('shelf.jpg', 900, 1200),
    ])->assertSessionHasNoErrors();

    $file = $shop->refresh()->settings['category_photos']['ზაფხული']['file'];
    Storage::disk(config('filesystems.default'))->assertExists(CategoryPhotos::path($shop->id, $file));
    expect($products['bag']->refresh()->category)->toBe('ზაფხული');

    $image = $this->getJson("/storefront/{$website->subdomain}/catalog.json")->json('categories.0.image');
    expect($image)->toContain("/categories/{$file}");
    $this->get($image)->assertOk();
    // The owner's own address for it (this page and the website preview).
    $this->actingAs($owner)->get(route('products.categories.photo', ['photo' => $file]))->assertOk();

    $this->actingAs($owner)->delete('/products/categories', ['name' => 'ზაფხული']);

    Storage::disk(config('filesystems.default'))->assertMissing(CategoryPhotos::path($shop->id, $file));
    expect($shop->refresh()->settings['category_photos'])->toBe([]);
});

it("shows a chosen product's photo for a category, keeps it through a rename, and goes back to automatic", function () {
    Storage::fake(config('filesystems.default'));
    [$owner, $shop] = ownerWithShop();
    $products = clothingProducts($shop);
    $products['bag']->update(['image_path' => "products/{$shop->id}/bag.jpg"]);
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]);
    $save = fn (array $data) => $this->actingAs($owner)->put('/products/categories', ['product_ids' => [$products['kept']->id], ...$data]);

    $save(['original' => 'ზაფხული', 'name' => 'ზაფხული', 'photo_source' => 'product', 'photo_product_id' => $products['bag']->id])->assertSessionHasNoErrors();
    $save(['original' => 'ზაფხული', 'name' => 'Summer', 'photo_source' => 'keep'])->assertSessionHasNoErrors();

    expect($shop->refresh()->settings['category_photos'])->toBe(['Summer' => ['product' => $products['bag']->id]])
        ->and($this->getJson("/storefront/{$website->subdomain}/catalog.json")->json('categories.0.image'))->toContain("/images/{$products['bag']->id}");

    $save(['original' => 'Summer', 'name' => 'Summer', 'photo_source' => 'auto'])->assertSessionHasNoErrors();

    expect($shop->refresh()->settings['category_photos'])->toBe([]);
});

it('refuses a product without a photo as the category photo', function () {
    [$owner, $shop] = ownerWithShop();
    $products = clothingProducts($shop);

    $this->actingAs($owner)->post('/products/categories', ['name' => 'X', 'photo_source' => 'product', 'photo_product_id' => $products['bag']->id])
        ->assertSessionHasErrors('photo_product_id');
});

it('lists the products without a category and gives them one from the list', function () {
    [$owner, $shop] = ownerWithShop();
    [$dress, $odd, $blank] = inShop($shop, fn () => [
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Red dress', 'category' => 'Dresses']),
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Odd thing', 'category' => null]),
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Blank thing', 'category' => '']),
    ]);

    $this->actingAs($owner)->get(route('products.index'))->assertInertia(fn (Assert $page) => $page->where('uncategorized', 2)->has('products.data', 3)->where('categoryNames', []));
    $this->get(route('products.index', ['category' => 'none']))->assertInertia(fn (Assert $page) => $page
        ->where('filters.category', 'none')->has('products.data', 2)->where('products.data.0.name', 'Blank thing')->where('categoryNames.0', 'Dresses'));

    $this->put(route('products.categories.assign'), ['name' => ' Gifts ', 'product_ids' => [$odd->id, $blank->id]])
        ->assertSessionHasNoErrors()->assertRedirect(route('products.index', ['category' => 'none']));

    expect($odd->fresh()->category)->toBe('Gifts')->and($blank->fresh()->category)->toBe('Gifts')->and($dress->fresh()->category)->toBe('Dresses')
        ->and($shop->fresh()->settings['category_order'])->toBe(['Gifts']);
    $this->get(route('products.index', ['category' => 'none']))->assertInertia(fn (Assert $page) => $page->where('uncategorized', 0)->where('hasAnyProducts', true)->has('products.data', 0));
});

it('never gives a category to another shop’s product', function () {
    [$owner] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    $foreign = inShop($otherShop, fn () => Product::factory()->create(['shop_id' => $otherShop->id, 'category' => null]));

    $this->actingAs($owner)->put(route('products.categories.assign'), ['name' => 'Gifts', 'product_ids' => [$foreign->id]])->assertSessionHasErrors('product_ids.0');
    expect(inShop($otherShop, fn () => $foreign->fresh()->category))->toBeNull();
});
