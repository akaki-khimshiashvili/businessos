<?php

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockRequest;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => Carbon::setTestNow('2026-12-13 12:00:00'));

afterEach(fn () => Carbon::setTestNow());

it('lists the most wanted product first, counting each buyer once', function () {
    [$owner, $shop] = ownerWithShop();

    inShop($shop, function () use ($shop) {
        $popular = Product::factory()->withVariants(['S', 'M'], 0)->create(['shop_id' => $shop->id, 'name' => 'Popular']);
        $quiet = Product::factory()->withVariants(['S'], 0)->create(['shop_id' => $shop->id, 'name' => 'Quiet']);
        $ask = fn (Product $product, ProductVariant $variant, array $overrides = []): StockRequest => StockRequest::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'product_variant_id' => $variant->id, ...$overrides]);

        // One buyer wants both sizes, another wants one.
        $first = $ask($popular, $popular->variants[0]);
        $ask($popular, $popular->variants[1], ['chat_conversation_id' => $first->chat_conversation_id]);
        $ask($popular, $popular->variants[0]);
        // Asked last, but fewer people.
        $ask($quiet, $quiet->variants[0]);
    });

    $this->actingAs($owner)->get('/customers/waiting')->assertInertia(fn (Assert $page) => $page
        ->where('groups.0.name', 'Popular')
        ->where('groups.0.people', 2)
        ->has('groups.0.waiting', 3)
        ->where('groups.1.people', 1));
});

it('fills the page with sample buyers in every state without touching stock, and takes them away again', function () {
    [$owner, $shop] = ownerWithShop();

    $stock = inShop($shop, function () use ($shop) {
        Product::factory()->withVariants(['S', 'M'], 0)->create(['shop_id' => $shop->id]);
        Product::factory()->withVariants(['S', 'M'], 4)->create(['shop_id' => $shop->id]);

        return ProductVariant::query()->pluck('stock_qty', 'id')->all();
    });

    $this->artisan('demo:waiting', ['shop' => $shop->id])->assertSuccessful();
    $this->artisan('demo:waiting', ['shop' => $shop->id])->assertFailed();
    $this->artisan('demo:waiting', ['shop' => $shop->id, '--fresh' => true])->assertSuccessful();

    $this->actingAs($owner)->get('/customers/waiting')->assertInertia(fn (Assert $page) => $page
        ->where('counts', ['all' => 10, 'soldout' => 6, 'back' => 4])
        ->where('groups.0.people', 6)
        ->where('groups.1.waiting', fn ($rows) => collect($rows)->pluck('status')->sort()->values()->all() === ['call', 'send', 'told', 'told']));

    expect(inShop($shop, fn () => ProductVariant::query()->pluck('stock_qty', 'id')->all()))->toBe($stock);
});
