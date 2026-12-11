<?php

use App\Models\Product;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Hints next to a product's name: that the translator named it in Georgian, and that another product already has it.
*/

/**
 * @return array<string, mixed>
 */
function renamedProductPayload(string $name): array
{
    return [
        'name' => $name,
        'name_en' => 'Ankle boots',
        'sell_price' => '120',
        'is_active' => true,
        'variants' => [['size' => '38', 'color' => '', 'stock_qty' => 2]],
    ];
}

it('shows the owner a product was named in Georgian, until they rename it', function () {
    [$owner, $shop] = ownerWithShop();
    $product = inShop($shop, fn () => Product::factory()->create([
        'shop_id' => $shop->id,
        'name' => 'ტერფზევითი ფეხსაცმელი',
        'name_en' => 'Ankle boots',
        'name_translated_at' => now(),
    ]));

    $this->actingAs($owner)->get("/products/{$product->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->where('product.nameTranslated', true)
        ->where('product.nameEn', 'Ankle boots'));
    $this->actingAs($owner)->get('/products')->assertInertia(fn (Assert $page) => $page
        ->where('products.data.0.nameTranslated', true)
        ->where('products.data.0.nameEn', 'Ankle boots'));

    // Saving without touching the name keeps the hint.
    $this->actingAs($owner)->put("/products/{$product->id}", renamedProductPayload('ტერფზევითი ფეხსაცმელი'))->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $product->fresh()->name_translated_at))->not->toBeNull();

    $this->actingAs($owner)->put("/products/{$product->id}", renamedProductPayload('მოკლე ჩექმა'))->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $product->fresh()))->name->toBe('მოკლე ჩექმა')->name_translated_at->toBeNull();

    $this->actingAs($owner)->get("/products/{$product->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->where('product.nameTranslated', false));
});

it('gives the form the names of the shop\'s other products, to warn about a duplicate', function () {
    [$owner, $shop] = ownerWithShop();
    [$dress, $boots] = inShop($shop, fn () => [
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი კაბა', 'name_en' => 'Black dress']),
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'ჩექმა', 'name_en' => null]),
    ]);
    [, $otherShop] = ownerWithShop();
    inShop($otherShop, fn () => Product::factory()->create(['shop_id' => $otherShop->id, 'name' => 'სხვისი']));

    $this->actingAs($owner)->get('/products/create')->assertInertia(fn (Assert $page) => $page
        ->has('otherNames', 2)
        ->where('otherNames', fn ($names) => collect($names)->pluck('id')->sort()->values()->all() === [$dress->id, $boots->id])
        ->where('otherNames', fn ($names) => collect($names)->firstWhere('id', $dress->id)['nameEn'] === 'Black dress'));

    $this->actingAs($owner)->get("/products/{$boots->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->has('otherNames', 1)
        ->where('otherNames.0', ['id' => $dress->id, 'name' => 'შავი კაბა', 'nameEn' => 'Black dress']));
});
