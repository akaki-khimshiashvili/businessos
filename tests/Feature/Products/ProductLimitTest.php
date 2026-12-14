<?php

use App\Enums\BusinessType;
use App\Enums\Plan;
use App\Models\Product;
use App\Models\Shop;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The plan's limit on products for sale (see App\Services\Catalog\ProductLimit). The import, Shopify and post scanner
| paths are tested with their own features.
*/

beforeEach(function () {
    config(['businessos.plans.start.products' => 2]);
});

/**
 * @return array<string, mixed>
 */
function limitPayload(array $overrides = []): array
{
    return [
        'name' => 'Linen dress', 'sell_price' => '20', 'is_active' => 1,
        'variants' => [['size' => 'M', 'color' => '', 'stock_qty' => 1]],
        ...$overrides,
    ];
}

function productsForSale(Shop $shop): int
{
    return inShop($shop, fn (): int => Product::query()->where('is_active', true)->count());
}

function limitProducts(Shop $shop, int $count, array $attributes = []): void
{
    inShop($shop, fn () => Product::factory()->count($count)->create(['shop_id' => $shop->id, ...$attributes]));
}

it('gives each shop plan its limit, the trial the trial plan’s, and clinics none', function () {
    config(['businessos.plans.start.products' => 60]);

    expect(Plan::Start->productLimit())->toBe(60)
        ->and(Plan::Business->productLimit())->toBe(150)
        ->and(Plan::Pro->productLimit())->toBe(350);

    foreach (Plan::forType(BusinessType::Clinic) as $plan) {
        expect($plan->productLimit())->toBeNull();
    }

    [, $shop] = ownerWithShop();
    expect($shop->productLimit())->toBe(60);

    $shop->startTrial();
    expect($shop->productLimit())->toBe(150);

    $shop->update(['settings' => ['plan' => 'pro', 'ai_replies_per_month' => 90000]]);
    expect($shop->productLimit())->toBe(350);
});

it('tells the owner when adding a product for sale would pass the limit, and lets them add it hidden', function () {
    [$owner, $shop] = ownerWithShop();
    limitProducts($shop, 2);

    $this->actingAs($owner)->post('/products', limitPayload())
        ->assertSessionHasErrors(['is_active' => 'Your plan allows 2 products for sale at a time. Hide another product, or choose a bigger plan.']);
    expect(inShop($shop, fn (): int => Product::query()->count()))->toBe(2);

    $this->post('/products', limitPayload(['is_active' => 0]))->assertSessionHasNoErrors();

    $product = inShop($shop, fn () => Product::query()->where('name', 'Linen dress')->sole());
    expect($product->is_active)->toBeFalse()
        ->and($product->hidden_by_limit)->toBeFalse();
});

it('lets a product already for sale be edited, and blocks putting a hidden one back up until there is room', function () {
    [$owner, $shop] = ownerWithShop();
    limitProducts($shop, 2);
    limitProducts($shop, 1, ['is_active' => false]);
    [$first, $hidden] = inShop($shop, fn () => [Product::query()->where('is_active', true)->firstOrFail(), Product::query()->where('is_active', false)->sole()]);

    $this->actingAs($owner)->put("/products/{$first->id}", limitPayload(['name' => 'Renamed']))->assertSessionHasNoErrors();
    $this->put("/products/{$hidden->id}", limitPayload(['name' => 'Back']))->assertSessionHasErrors('is_active');

    $this->put("/products/{$first->id}", limitPayload(['name' => 'Renamed', 'is_active' => 0]))->assertSessionHasNoErrors();
    $this->put("/products/{$hidden->id}", limitPayload(['name' => 'Back']))->assertSessionHasNoErrors();

    expect(productsForSale($shop))->toBe(2)
        ->and(inShop($shop, fn () => $hidden->fresh()->is_active))->toBeTrue();
});

it('saves a product hidden, without failing, when code adds it over the limit', function () {
    [, $shop] = ownerWithShop();
    limitProducts($shop, 3);

    $products = inShop($shop, fn () => Product::query()->orderBy('id')->get());

    expect($products->pluck('is_active')->all())->toBe([true, true, false])
        ->and($products->pluck('hidden_by_limit')->all())->toBe([false, false, true]);
});

it('keeps every product after a move to a smaller plan, and only blocks adding more', function () {
    config(['businessos.billing.self_serve' => true]);
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['plan' => 'pro']]);
    limitProducts($shop, 4);

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'start', 'period' => 'monthly'])->assertSessionHasNoErrors();

    expect(productsForSale($shop))->toBe(4);

    $first = inShop($shop, fn () => Product::query()->firstOrFail());
    $this->put("/products/{$first->id}", limitPayload(['name' => 'Still for sale']))->assertSessionHasNoErrors();
    $this->post('/products', limitPayload())->assertSessionHasErrors('is_active');

    expect(productsForSale($shop))->toBe(4);
});

it('shows how many of the plan’s products are for sale on the products page', function () {
    [$owner, $shop] = ownerWithShop();
    limitProducts($shop, 1);
    limitProducts($shop, 1, ['is_active' => false]);

    $this->actingAs($owner)->get('/products')->assertInertia(fn (Assert $page) => $page
        ->where('productLimit', ['used' => 1, 'limit' => 2]));
});

it('moves a stored Lite plan to Starter', function () {
    [, $shop] = ownerWithShop();
    $shop->update(['settings' => ['plan' => 'lite']]);

    (require database_path('migrations/2026_12_14_124427_move_lite_plan_to_start.php'))->up();

    expect($shop->fresh()->settings['plan'])->toBe('start');
});
