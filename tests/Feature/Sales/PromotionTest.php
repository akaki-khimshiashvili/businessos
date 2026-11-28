<?php

use App\Enums\ChatIntent;
use App\Enums\PromotionType;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Shop;
use App\Services\Assistant\OrderCheck;
use App\Services\Catalog\PromotionPricer;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Sales: what things cost while they run, and the owner's Sales pages.
*/

/**
 * @param  array<string, int|null>  $settings
 * @param  list<Product>  $products  Empty: every product
 */
function saleIn(Shop $shop, PromotionType $type, array $settings, array $products = [], array $attributes = []): Promotion
{
    return inShop($shop, function () use ($shop, $type, $settings, $products, $attributes): Promotion {
        $promotion = Promotion::factory()->ofType($type, $settings)->create(['shop_id' => $shop->id, 'all_products' => $products === [], ...$attributes]);
        $promotion->products()->sync(array_map(fn (Product $product): int => $product->id, $products));

        return $promotion;
    });
}

function productIn(Shop $shop, string $name, int $price): Product
{
    return inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'name' => $name, 'sell_price' => $price]));
}

/**
 * @param  list<array{0: Product, 1: int}>  $items
 * @return array<string, mixed>
 */
function quoteIn(Shop $shop, array $items, ?string $delivery = null): array
{
    return inShop($shop, fn () => app(PromotionPricer::class)->quote(
        array_map(fn (array $item): array => ['productId' => $item[0]->id, 'quantity' => $item[1]], $items), $shop, delivery: $delivery,
    ));
}

it('lowers each item by the best per-item sale, without adding sales up', function () {
    [, $shop] = ownerWithShop();
    $dress = productIn($shop, 'კაბა', 10000);
    saleIn($shop, PromotionType::Percent, ['percent' => 20]);
    saleIn($shop, PromotionType::AmountOff, ['amount' => 3000], [$dress]);

    $quote = quoteIn($shop, [[$dress, 2]]);

    expect($quote['lines'][0]['unit'])->toBe(7000)
        ->and($quote['total'])->toBe(14000);
});

it('gives the cheapest item free in a 1+1, and mixes products', function () {
    [, $shop] = ownerWithShop();
    $dress = productIn($shop, 'კაბა', 10000);
    $scarf = productIn($shop, 'შარფი', 4000);
    saleIn($shop, PromotionType::BuyGet, ['buy' => 1, 'get' => 1, 'get_percent' => 100]);

    expect(quoteIn($shop, [[$dress, 1], [$scarf, 1]])['total'])->toBe(10000)
        // Three items: one pair, the third pays full price.
        ->and(quoteIn($shop, [[$dress, 3]])['total'])->toBe(20000);
});

it('handles 2+1, second-at-half-price and bundles', function () {
    [, $shop] = ownerWithShop();
    $shirt = productIn($shop, 'მაისური', 3000);
    $jeans = productIn($shop, 'ჯინსი', 9000);
    saleIn($shop, PromotionType::BuyGet, ['buy' => 2, 'get' => 1, 'get_percent' => 100], [$shirt]);
    saleIn($shop, PromotionType::BuyGet, ['buy' => 1, 'get' => 1, 'get_percent' => 50], [$jeans]);

    expect(quoteIn($shop, [[$shirt, 3]])['total'])->toBe(6000)
        ->and(quoteIn($shop, [[$jeans, 2]])['total'])->toBe(13500);

    [, $other] = ownerWithShop();
    $sock = productIn($other, 'წინდა', 1500);
    saleIn($other, PromotionType::Bundle, ['quantity' => 3, 'price' => 3000]);

    expect(quoteIn($other, [[$sock, 4]])['total'])->toBe(4500);
});

it('adds an order discount from a minimum amount, free delivery and a gift', function () {
    [, $shop] = ownerWithShop();
    $shop->update(['settings' => [...($shop->settings ?? []), 'delivery_fee' => 500]]);
    $coat = productIn($shop, 'ქურთუკი', 20000);
    $gift = productIn($shop, 'სამაჯური', 1000);
    saleIn($shop, PromotionType::OrderDiscount, ['min_total' => 15000, 'percent' => 10]);
    saleIn($shop, PromotionType::FreeDelivery, ['min_total' => 15000]);
    saleIn($shop, PromotionType::Gift, ['gift_product_id' => $gift->id, 'min_total' => null]);

    $quote = quoteIn($shop, [[$coat, 1]], 'courier');

    expect($quote['discount'])->toBe(2000)
        ->and($quote['deliveryFee'])->toBe(0)
        ->and($quote['total'])->toBe(18000)
        ->and($quote['gifts'][0]->id)->toBe($gift->id);
});

it('only counts sales that are switched on and within their dates', function () {
    [, $shop] = ownerWithShop();
    $dress = productIn($shop, 'კაბა', 10000);
    saleIn($shop, PromotionType::Percent, ['percent' => 50], attributes: ['is_active' => false]);
    saleIn($shop, PromotionType::Percent, ['percent' => 40], attributes: ['starts_on' => now()->addDay()->toDateString()]);
    saleIn($shop, PromotionType::Percent, ['percent' => 30], attributes: ['ends_on' => now()->subDay()->toDateString()]);
    saleIn($shop, PromotionType::Percent, ['percent' => 10], attributes: ['ends_on' => now()->toDateString()]);

    expect(quoteIn($shop, [[$dress, 1]])['total'])->toBe(9000);
});

it('checks the AI assistant’s totals against the sale prices', function () {
    [, $shop] = ownerWithShop();
    $shop->update(['settings' => [...($shop->settings ?? []), 'delivery_fee' => 500]]);
    $dress = productIn($shop, 'კაბა', 10000);
    saleIn($shop, PromotionType::Percent, ['percent' => 20]);

    $total = inShop($shop, fn () => app(OrderCheck::class)->total(['items' => [['productId' => $dress->id, 'quantity' => 1]], 'delivery' => 'courier'], $shop));

    expect($total)->toBe(8500);
});

it('lets the owner create a sale on chosen products, and shows it on the list', function () {
    [$owner, $shop] = ownerWithShop();
    $dress = productIn($shop, 'კაბა', 10000);

    $this->actingAs($owner)->post('/sales', [
        'name' => '1+1 კაბებზე', 'type' => 'buy_get', 'buy' => 1, 'get' => 1, 'get_percent' => 100,
        'all_products' => false, 'product_ids' => [$dress->id], 'starts_on' => '', 'ends_on' => now()->addWeek()->toDateString(), 'is_active' => true, 'note' => '',
    ])->assertRedirect('/sales')->assertSessionHasNoErrors();

    $this->actingAs($owner)->get('/sales')->assertInertia(fn (Assert $page) => $page
        ->component('Sales/Index')
        ->where('promotions.0.name', '1+1 კაბებზე')
        ->where('promotions.0.rule', '1+1')
        ->where('promotions.0.state', 'running')
        ->where('promotions.0.productCount', 1)
        ->where('counts.running', 1));
});

it('asks for the numbers each kind of sale needs, and for products', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post('/sales', ['name' => 'x', 'type' => 'bundle', 'all_products' => false, 'product_ids' => [], 'is_active' => true])
        ->assertSessionHasErrors(['quantity', 'price', 'product_ids']);
});

it('keeps sales the owner’s decision, and other shops’ sales out of reach', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $sale = saleIn($shop, PromotionType::Percent, ['percent' => 10]);
    [$otherOwner] = ownerWithShop();

    $this->actingAs($staff)->get('/sales')->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    $this->actingAs($staff)->post('/sales', ['name' => 'x', 'type' => 'percent', 'percent' => 10, 'all_products' => true, 'is_active' => true])->assertForbidden();
    $this->actingAs($staff)->patch("/sales/{$sale->id}/active")->assertForbidden();
    $this->actingAs($otherOwner)->get("/sales/{$sale->id}/edit")->assertNotFound();
});

it('pauses and restarts a sale', function () {
    [$owner, $shop] = ownerWithShop();
    $sale = saleIn($shop, PromotionType::Percent, ['percent' => 10]);

    $this->actingAs($owner)->patch("/sales/{$sale->id}/active")->assertRedirect();

    expect(inShop($shop, fn () => $sale->fresh()->state()))->toBe('paused');
});

it('fills in the sale form from the owner’s own words (without AI: common patterns)', function () {
    [$owner, $shop] = ownerWithShop();
    $dress = productIn($shop, 'საღამოს კაბა', 10000);
    productIn($shop, 'ჯინსი', 9000);

    $this->actingAs($owner)->post('/sales/draft', ['text' => '1+1 ყველა კაბაზე'])->assertRedirect('/sales/new');

    $this->actingAs($owner)->get('/sales/new')->assertInertia(fn (Assert $page) => $page
        ->component('Sales/Edit')
        ->where('promotion.type', 'buy_get')
        ->where('promotion.buy', '1')
        ->where('promotion.get', '1')
        ->where('promotion.get_percent', '100')
        ->where('ai.understood', true)
        ->where('ai.byAi', false)
        ->has('ai.key'));
});

it('fills an order from a chat with the sale prices, the deal discount and free delivery', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => [...($shop->settings ?? []), 'delivery_fee' => 500]]);
    $dress = productIn($shop, 'კაბა', 10000);
    saleIn($shop, PromotionType::Percent, ['percent' => 10], [$dress]);
    saleIn($shop, PromotionType::BuyGet, ['buy' => 1, 'get' => 1, 'get_percent' => 100], [$dress], ['name' => '1+1']);
    saleIn($shop, PromotionType::FreeDelivery, ['min_total' => null]);
    $chat = inShop($shop, fn () => ChatConversation::factory()->intent(ChatIntent::Order)->create([
        'shop_id' => $shop->id,
        'extracted' => ['phone' => '+995599112233', 'city' => 'თბილისი', 'address' => 'ვაკე', 'items' => [['productId' => $dress->id, 'name' => 'კაბა', 'size' => null, 'color' => null, 'quantity' => 2]]],
    ]));

    $this->actingAs($owner)->get("/orders/new?chat={$chat->id}")->assertInertia(fn (Assert $page) => $page
        ->where('draft.items.0.unitPrice', '90')
        ->where('draft.discount', '90')
        ->where('draft.deliveryFee', '0')
        ->where('draft.note', fn (string $note): bool => str_contains($note, '1+1')));
});

it('lets the owner make the most expensive item the discounted one, or set its price', function () {
    [, $shop] = ownerWithShop();
    $dress = productIn($shop, 'კაბა', 10000);
    $scarf = productIn($shop, 'შარფი', 4000);
    saleIn($shop, PromotionType::BuyGet, ['buy' => 1, 'get' => 1, 'get_percent' => 50, 'discount_on' => 'priciest']);

    // The 100 ₾ dress is the half-price one: 50 + 40.
    expect(quoteIn($shop, [[$dress, 1], [$scarf, 1]])['total'])->toBe(9000);

    [, $other] = ownerWithShop();
    $jeans = productIn($other, 'ჯინსი', 9000);
    saleIn($other, PromotionType::BuyGet, ['buy' => 1, 'get' => 1, 'get_price' => 1000]);

    // Second pair for 10 ₾.
    expect(quoteIn($other, [[$jeans, 2]])['total'])->toBe(10000);
});

it('saves a “second one for a set price” deal from the form', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/sales', [
        'name' => 'მეორე 10 ლარად', 'type' => 'buy_get', 'buy' => 1, 'get' => 1, 'get_mode' => 'price', 'get_price' => '10', 'get_percent' => '',
        'discount_on' => 'cheapest', 'all_products' => true, 'is_active' => true,
    ])->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Promotion::sole()->settings))->toBe(['buy' => 1, 'get' => 1, 'get_price' => 1000, 'discount_on' => 'cheapest']);
});

it('reads a set price typed in Latin-letter Georgian even without AI', function () {
    [$owner, $shop] = ownerWithShop();
    productIn($shop, 'კაბა', 10000);

    $this->actingAs($owner)->post('/sales/draft', ['text' => 'nebismieri 2 nivti ertad kompleqti 150 lari'])->assertRedirect('/sales/new');

    $this->actingAs($owner)->get('/sales/new')->assertInertia(fn (Assert $page) => $page
        ->where('ai.understood', true)
        ->where('promotion.type', 'bundle')
        ->where('promotion.quantity', '2')
        ->where('promotion.price', '150')
        ->where('promotion.all_products', true));
});

it('creates sales from the owner’s words on Lite and with the month’s AI chats used up', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['plan' => 'lite']]);
    productIn($shop, 'საღამოს კაბა', 10000);

    $this->actingAs($owner)->post('/sales/draft', ['text' => '1+1 ყველა კაბაზე'])->assertRedirect('/sales/new');

    $this->actingAs($owner)->get('/sales/new')->assertInertia(fn (Assert $page) => $page->where('promotion.type', 'buy_get')->where('ai.understood', true));
});
