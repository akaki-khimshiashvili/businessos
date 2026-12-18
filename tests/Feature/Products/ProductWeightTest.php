<?php

use App\Models\Product;
use Inertia\Testing\AssertableInertia as Assert;

/*
| What a product weighs (kg), typed on the product form and used for courier parcels.
*/

/**
 * @return array<string, mixed>
 */
function weightProductPayload(array $overrides = []): array
{
    return [
        'name' => 'ჩანთა',
        'sell_price' => '50',
        'is_active' => true,
        'variants' => [['size' => null, 'color' => null, 'stock_qty' => 3]],
        ...$overrides,
    ];
}

it('saves a weight typed with a comma or a dot', function (string $typed, string $stored) {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/products', weightProductPayload(['weight_kg' => $typed]))->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Product::sole()->weight_kg))->toBe($stored);
})->with([
    'comma' => ['0,5', '0.500'],
    'dot' => ['2.25', '2.250'],
    'whole' => ['1', '1.000'],
    'smallest' => ['0.001', '0.001'],
]);

it('keeps the weight optional', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/products', weightProductPayload(['weight_kg' => '']))->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Product::sole()->weight_kg))->toBeNull();
});

it('refuses a weight that is not a sensible number', function (string $typed) {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/products', weightProductPayload(['weight_kg' => $typed]))->assertSessionHasErrors('weight_kg');

    expect(inShop($shop, fn () => Product::count()))->toBe(0);
})->with(['text' => 'heavy', 'zero' => '0', 'negative' => '-1', 'too big' => '1000,5']);

it('shows the saved weight when editing and to the order form', function () {
    [$owner, $shop] = ownerWithShop();
    $product = inShop($shop, fn () => Product::factory()->withVariants(['M'])->create(['shop_id' => $shop->id, 'weight_kg' => 0.3]));
    inShop($shop, fn () => Product::factory()->withVariants(['M'])->create(['shop_id' => $shop->id, 'weight_kg' => null]));

    $this->actingAs($owner)->get("/products/{$product->id}/edit")
        ->assertInertia(fn (Assert $page) => $page->where('product.weightKg', '0.3'));

    $this->get('/orders/new')->assertInertia(fn (Assert $page) => $page
        ->where('products', fn ($products) => collect($products)->pluck('weightKg')->sort()->values()->all() === [null, '0.3']));
});

it('updates and clears the weight', function () {
    [$owner, $shop] = ownerWithShop();
    $product = inShop($shop, fn () => Product::factory()->withVariants(['M'])->create(['shop_id' => $shop->id, 'weight_kg' => 0.3]));
    $variant = inShop($shop, fn () => $product->variants()->first());
    $payload = weightProductPayload(['variants' => [['id' => $variant->id, 'size' => 'M', 'color' => null, 'stock_qty' => 1]]]);

    $this->actingAs($owner)->put("/products/{$product->id}", [...$payload, 'weight_kg' => '1,5'])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $product->fresh()->weight_kg))->toBe('1.500');

    $this->put("/products/{$product->id}", [...$payload, 'weight_kg' => ''])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $product->fresh()->weight_kg))->toBeNull();
});
