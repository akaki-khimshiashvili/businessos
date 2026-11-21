<?php

use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductImport;
use App\Models\Scopes\ShopScope;
use App\Support\Tenancy\CurrentShop;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Products, variants, imports and customers of shop B are invisible and untouchable for shop A.
 */

beforeEach(function () {
    [$this->ownerA, $this->shopA] = ownerWithShop();
    [$this->ownerB, $this->shopB] = ownerWithShop();

    $this->productB = inShop($this->shopB, fn () => Product::factory()->withVariants(['M'])->create(['shop_id' => $this->shopB->id, 'name' => 'B secret dress', 'sku' => 'B-1']));
    $this->customerB = inShop($this->shopB, fn () => Customer::factory()->create(['shop_id' => $this->shopB->id, 'name' => 'B secret buyer', 'phone' => '+995555777888']));
    $this->importB = inShop($this->shopB, fn () => ProductImport::factory()->create(['shop_id' => $this->shopB->id]));

    app(CurrentShop::class)->clear();
});

it('never lists shop B products or customers for shop A', function () {
    $this->actingAs($this->ownerA)->get('/products')->assertInertia(fn (Assert $page) => $page->has('products.data', 0)->where('hasAnyProducts', false));
    $this->actingAs($this->ownerA)->get('/products?q=B')->assertInertia(fn (Assert $page) => $page->has('products.data', 0));
    $this->actingAs($this->ownerA)->get('/customers?q=555777888')->assertInertia(fn (Assert $page) => $page->has('customers.data', 0));
});

it('returns 404 for shop B records', function () {
    $this->actingAs($this->ownerA)->get("/products/{$this->productB->id}/edit")->assertNotFound();
    $this->actingAs($this->ownerA)->get("/customers/{$this->customerB->id}")->assertNotFound();
    $this->actingAs($this->ownerA)->get("/customers/{$this->customerB->id}/edit")->assertNotFound();
    $this->actingAs($this->ownerA)->get("/products/import/{$this->importB->id}")->assertNotFound();
});

it('does not let shop A change or delete shop B records', function () {
    $this->actingAs($this->ownerA)->put("/products/{$this->productB->id}", [
        'name' => 'Hacked', 'sell_price' => '1', 'variants' => [['size' => 'M', 'stock_qty' => 0]],
    ])->assertNotFound();
    $this->actingAs($this->ownerA)->delete("/products/{$this->productB->id}")->assertNotFound();
    $this->actingAs($this->ownerA)->put("/customers/{$this->customerB->id}", ['name' => 'Hacked'])->assertNotFound();
    $this->actingAs($this->ownerA)->delete("/customers/{$this->customerB->id}")->assertNotFound();
    $this->actingAs($this->ownerA)->put("/products/import/{$this->importB->id}", ['mapping' => ['name' => 0]])->assertNotFound();

    expect(Product::withoutGlobalScope(ShopScope::class)->find($this->productB->id)->name)->toBe('B secret dress')
        ->and(Customer::withoutGlobalScope(ShopScope::class)->find($this->customerB->id)->name)->toBe('B secret buyer');
});

it('does not let shop A attach shop B variants to its own product', function () {
    $productA = inShop($this->shopA, fn () => Product::factory()->withVariants(['S'])->create(['shop_id' => $this->shopA->id]));
    $variantB = inShop($this->shopB, fn () => $this->productB->variants()->sole());
    app(CurrentShop::class)->clear();

    $this->actingAs($this->ownerA)->put("/products/{$productA->id}", [
        'name' => 'A', 'sell_price' => '10',
        'variants' => [['id' => $variantB->id, 'size' => 'M', 'stock_qty' => 99]],
    ])->assertSessionHasNoErrors();

    expect(inShop($this->shopB, fn () => $variantB->fresh()->stock_qty))->toBe(5)
        ->and(inShop($this->shopB, fn () => $variantB->fresh()->product_id))->toBe($this->productB->id);
});

it('does not serve shop B product photos even with a valid signed link', function () {
    $this->productB->forceFill(['image_path' => 'products/x.jpg'])->saveQuietly();
    $url = URL::temporarySignedRoute('products.image', now()->addMinutes(5), ['product' => $this->productB->id]);

    $this->actingAs($this->ownerA)->get($url)->assertNotFound();
});
