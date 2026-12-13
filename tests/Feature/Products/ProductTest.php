<?php

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShopWebsite;
use App\Services\Website\StorefrontCatalog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return array<string, mixed>
 */
function productPayload(array $overrides = []): array
{
    return [
        'name' => 'საზაფხულო კაბა',
        'sku' => 'DR-1',
        'sell_price' => '69,50',
        'cost_price' => '28',
        'is_active' => true,
        'variants' => [
            ['size' => 'S', 'color' => 'შავი', 'stock_qty' => 3],
            ['size' => 'M', 'color' => 'შავი', 'stock_qty' => 5],
        ],
        ...$overrides,
    ];
}

it('lets the owner add a product with variants and prices in tetri', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/products', productPayload())
        ->assertSessionHasNoErrors()
        ->assertRedirect('/products');

    $product = inShop($shop, fn () => Product::with('variants')->sole());

    expect($product)
        ->name->toBe('საზაფხულო კაბა')
        ->sell_price->toBe(6950)
        ->cost_price->toBe(2800)
        ->shop_id->toBe($shop->id)
        ->and($product->variants->pluck('stock_qty', 'size')->all())->toBe(['S' => 3, 'M' => 5])
        ->and($product->variants->every(fn (ProductVariant $variant) => $variant->shop_id === $shop->id))->toBeTrue();
});

it('ignores cost prices sent by staff', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    $this->actingAs($staff)->post('/products', productPayload(['cost_price' => '999']))->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Product::sole()->cost_price))->toBe(0);
});

it('keeps the cost price when staff edit a product', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $product = inShop($shop, fn () => Product::factory()->withVariants(['M'])->create(['shop_id' => $shop->id, 'cost_price' => 3000]));
    $variant = inShop($shop, fn () => $product->variants()->sole());

    $this->actingAs($staff)->put("/products/{$product->id}", productPayload([
        'cost_price' => '1',
        'variants' => [['id' => $variant->id, 'size' => 'M', 'color' => '', 'stock_qty' => 9]],
    ]))->assertSessionHasNoErrors();

    expect($product->fresh()->cost_price)->toBe(3000)
        ->and($variant->fresh()->stock_qty)->toBe(9);
});

it('hides cost prices from staff in the product list and form', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $product = inShop($shop, fn () => Product::factory()->withVariants()->create(['shop_id' => $shop->id]));

    $this->actingAs($staff)->get('/products')->assertInertia(fn (Assert $page) => $page
        ->component('Products/Index')
        ->where('products.data.0.costPrice', null)
        ->where('canImport', true));

    $this->actingAs($staff)->get("/products/{$product->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->where('showCost', false)
        ->where('product.costPrice', null)
        ->where('canDelete', false));
});

it('shows cost prices to the owner', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => Product::factory()->withVariants()->create(['shop_id' => $shop->id, 'cost_price' => 1500]));

    $this->actingAs($owner)->get('/products')->assertInertia(fn (Assert $page) => $page
        ->where('products.data.0.costPrice', 1500)
        ->where('products.data.0.stock', 15)
        ->where('canImport', true));
});

it('syncs variants on update: keeps, changes, adds and removes', function () {
    [$owner, $shop] = ownerWithShop();
    $product = inShop($shop, fn () => Product::factory()->withVariants(['S', 'M', 'L'])->create(['shop_id' => $shop->id]));
    [$small, $medium] = inShop($shop, fn () => $product->variants()->get()->all());

    $this->actingAs($owner)->put("/products/{$product->id}", productPayload([
        'variants' => [
            ['id' => $small->id, 'size' => 'S', 'color' => '', 'stock_qty' => 1],
            ['id' => $medium->id, 'size' => 'M', 'color' => '', 'stock_qty' => 2],
            ['size' => 'XL', 'color' => '', 'stock_qty' => 7],
        ],
    ]))->assertSessionHasNoErrors();

    $sizes = inShop($shop, fn () => $product->variants()->pluck('stock_qty', 'size')->all());

    expect($sizes)->toBe(['S' => 1, 'M' => 2, 'XL' => 7]);
});

it('rejects duplicate size and color combinations', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post('/products', productPayload([
        'variants' => [
            ['size' => 'M', 'color' => 'შავი', 'stock_qty' => 1],
            ['size' => 'm', 'color' => 'შავი', 'stock_qty' => 2],
        ],
    ]))->assertSessionHasErrors('variants.1.size');
});

it('validates prices, names and stock', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post('/products', productPayload([
        'name' => '',
        'sell_price' => 'ძვირი',
        'variants' => [['size' => 'M', 'stock_qty' => -1]],
    ]))->assertSessionHasErrors(['name', 'sell_price', 'variants.0.stock_qty']);

    $this->actingAs($owner)->post('/products', productPayload(['variants' => []]))->assertSessionHasErrors('variants');
});

it('requires SKUs to be unique within a shop only', function () {
    [$owner, $shop] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    inShop($otherShop, fn () => Product::factory()->create(['shop_id' => $otherShop->id, 'sku' => 'DR-1']));

    $this->actingAs($owner)->post('/products', productPayload(['sku' => 'DR-1']))->assertSessionHasNoErrors();
    $this->actingAs($owner)->post('/products', productPayload(['sku' => 'DR-1']))->assertSessionHasErrors('sku');

    expect(inShop($shop, fn () => Product::count()))->toBe(1);
});

it('searches products by name or SKU', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, function () use ($shop) {
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი კაბა', 'sku' => 'A-1']);
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'ჯინსი', 'sku' => 'JN-77']);
    });

    $this->actingAs($owner)->get('/products?q=კაბა')->assertInertia(fn (Assert $page) => $page->has('products.data', 1)->where('products.data.0.name', 'შავი კაბა'));
    $this->actingAs($owner)->get('/products?q=jn-7')->assertInertia(fn (Assert $page) => $page->has('products.data', 1)->where('products.data.0.sku', 'JN-77'));
});

it('finds a product renamed into Georgian by the English name the owner typed', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'name' => 'თეთრი კეტები', 'name_en' => 'White sneakers']));

    $this->actingAs($owner)->get('/products?q=white')->assertInertia(fn (Assert $page) => $page->has('products.data', 1)->where('products.data.0.name', 'თეთრი კეტები'));
    $this->actingAs($owner)->get('/orders/new')->assertInertia(fn (Assert $page) => $page->where('products.0.nameEn', 'White sneakers'));
});

it('lets only the owner delete products', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $product = inShop($shop, fn () => Product::factory()->withVariants()->create(['shop_id' => $shop->id]));

    $this->actingAs($staff)->delete("/products/{$product->id}")->assertForbidden();
    $this->actingAs($owner)->delete("/products/{$product->id}")->assertRedirect('/products');

    expect(inShop($shop, fn () => Product::count()))->toBe(0)
        ->and(inShop($shop, fn () => ProductVariant::count()))->toBe(0);
});

it('stores product photos privately and serves them through signed links only', function () {
    Storage::fake('local');
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/products', productPayload(['image' => UploadedFile::fake()->image('dress.jpg', 600, 600)]))->assertSessionHasNoErrors();

    $product = inShop($shop, fn () => Product::sole());
    Storage::disk('local')->assertExists($product->image_path);

    $this->actingAs($owner)->get("/products/{$product->id}/image")->assertForbidden();

    $signedUrl = '';
    $this->actingAs($owner)->get("/products/{$product->id}/edit")->assertInertia(function (Assert $page) use (&$signedUrl) {
        $signedUrl = $page->toArray()['props']['product']['imageUrl'];
    });

    $this->actingAs($owner)->get($signedUrl)->assertOk();
});

it('deletes the old photo when it is removed', function () {
    Storage::fake('local');
    [$owner, $shop] = ownerWithShop();
    $this->actingAs($owner)->post('/products', productPayload(['image' => UploadedFile::fake()->image('dress.jpg')]));
    $product = inShop($shop, fn () => Product::with('variants')->sole());
    $path = $product->image_path;

    $this->actingAs($owner)->put("/products/{$product->id}", productPayload([
        'remove_image' => true,
        'variants' => [['id' => $product->variants[0]->id, 'size' => 'S', 'color' => 'შავი', 'stock_qty' => 3]],
    ]))->assertSessionHasNoErrors();

    expect($product->fresh()->image_path)->toBeNull();
    Storage::disk('local')->assertMissing($path);
});

it('counts and filters products that run low or are sold out, with stock per size', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, function () use ($shop) {
        Product::factory()->withVariants(['S', 'M'], stock: 5)->create(['shop_id' => $shop->id, 'name' => 'ა ბევრი']);
        Product::factory()->withVariants(['M'], stock: 2)->create(['shop_id' => $shop->id, 'name' => 'ბ ცოტა']);
        Product::factory()->withVariants(['L'], stock: 0)->create(['shop_id' => $shop->id, 'name' => 'გ არ არის']);
        // Hidden products are not on sale, so their stock is never "low" or "out".
        Product::factory()->inactive()->withVariants(['L'], stock: 0)->create(['shop_id' => $shop->id, 'name' => 'დ დამალული']);
    });

    $this->actingAs($owner)->get('/products')->assertInertia(fn (Assert $page) => $page
        ->where('counts', ['all' => 4, 'low' => 1, 'out' => 1])
        ->where('products.data.0.variants.0.label', fn (string $label): bool => str_starts_with($label, 'S'))
        ->where('products.data.0.variants.0.stock', 5));

    $this->actingAs($owner)->get('/products?stock=low')->assertInertia(fn (Assert $page) => $page
        ->has('products.data', 1)
        ->where('products.data.0.name', 'ბ ცოტა'));

    $this->actingAs($owner)->get('/products?stock=out')->assertInertia(fn (Assert $page) => $page
        ->has('products.data', 1)
        ->where('products.data.0.name', 'გ არ არის'));
});

it('flags a product as running low or sold out when one size is, even if the others are plentiful', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, function () use ($shop) {
        $product = Product::factory()->withVariants(['S', 'M', 'L'], stock: 20)->create(['shop_id' => $shop->id]);
        $product->variants()->where('size', 'M')->update(['stock_qty' => 0]);
        $product->variants()->where('size', 'L')->update(['stock_qty' => 2]);
    });

    foreach (['low', 'out'] as $filter) {
        $this->actingAs($owner)->get("/products?stock={$filter}")->assertInertia(fn (Assert $page) => $page
            ->where('counts', ['all' => 1, 'low' => 1, 'out' => 1])
            ->has('products.data', 1));
    }
});

it('saves the information for the assistant and keeps it off the website catalog', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post(route('products.store'), [
        'name' => 'White sneakers', 'sell_price' => '120', 'ai_notes' => '  Original, 1 year warranty  ',
        'variants' => [['size' => '40', 'color' => '', 'stock_qty' => 2]],
    ])->assertSessionHasNoErrors();

    $product = inShop($shop, fn () => Product::query()->sole());
    expect($product->ai_notes)->toBe('Original, 1 year warranty');

    $this->actingAs($owner)->get(route('products.edit', $product))
        ->assertInertia(fn ($page) => $page->where('product.aiNotes', 'Original, 1 year warranty'));

    $website = inShop($shop, fn () => ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]));
    expect(json_encode(app(StorefrontCatalog::class)->build($website)))->toContain('White sneakers')->not->toContain('warranty');
});
