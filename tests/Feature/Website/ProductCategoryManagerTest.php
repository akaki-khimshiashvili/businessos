<?php

use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopWebsite;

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
        ->where('categories', [['name' => 'ზაფხული', 'count' => 1, 'nameEn' => null]])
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
