<?php

use App\Models\Customer;
use App\Models\OnwayAccount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Services\Onway\OnwayShipper;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
| The parcel weight worked out from the products' weights: quantity x kg per piece, rounded up to 2 decimals.
*/

/**
 * An order with the given lines: [kg per piece or null for a product without one or 'custom' for a typed item, qty].
 *
 * @param  list<array{0: float|string|null, 1: int}>  $lines
 */
function weightedOrder(Shop $shop, array $lines): Order
{
    return inShop($shop, function () use ($shop, $lines): Order {
        $order = Order::factory()->create(['shop_id' => $shop->id]);

        foreach ($lines as [$weight, $qty]) {
            $variantId = null;

            if ($weight !== 'custom') {
                $product = Product::factory()->create(['shop_id' => $shop->id, 'weight_kg' => $weight]);
                $variantId = ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id])->id;
            }

            OrderItem::factory()->create(['order_id' => $order->id, 'shop_id' => $shop->id, 'variant_id' => $variantId, 'qty' => $qty]);
        }

        return $order;
    });
}

function weightAccount(Shop $shop): OnwayAccount
{
    return inShop($shop, fn () => OnwayAccount::factory()->create(['shop_id' => $shop->id]));
}

it('snaps a weight up to Onway’s brackets', function (float $kg, float $expected) {
    expect(OnwayShipper::snapWeight($kg))->toBe($expected);
})->with([
    [0.01, 0.5], [0.49, 0.5], [0.5, 0.5], [0.5000001, 0.5], [0.501, 1.0], [1.0, 1.0], [1.0000001, 1.0], [1.01, 5.0], [5.0, 5.0], [5.2, 10.0],
    [10.0, 10.0], [10.1, 15.0], [12.4, 15.0], [15.0, 15.0], [16.0, 20.0], [40.0, 50.0], [999.0, 1000.0], [1000.0, 1000.0], [1000.5, 1000.5],
]);

it('sums quantity times weight and snaps it to a bracket', function (array $lines, float $expected) {
    [, $shop] = ownerWithShop();

    expect(inShop($shop, fn () => OnwayShipper::parcelWeightFor(weightedOrder($shop, $lines))))->toBe($expected);
})->with([
    'light parcel' => [[[0.1, 2]], 0.5],
    'exactly half a kilo' => [[[0.25, 2]], 0.5],
    '0.3 x 2 + 0.5 is 1.1 kg' => [[[0.3, 2], [0.5, 1]], 5.0],
    'exactly one kilo' => [[[0.5, 2]], 1.0],
    'over five kilos' => [[[2.5, 2], [0.3, 1]], 10.0],
    'heavy parcels go to the next bracket' => [[[4, 3]], 15.0],
]);

it('does not know the weight when a line has none, and never guesses', function (array $lines, array $names) {
    [, $shop] = ownerWithShop();
    $order = weightedOrder($shop, $lines);

    expect(inShop($shop, fn () => OnwayShipper::parcelWeightFor($order)))->toBeNull()
        ->and(inShop($shop, fn () => count(OnwayShipper::unweightedItems($order))))->toBe(count($names));
})->with([
    'a product without a weight' => [[[0.5, 2], [null, 3]], ['x']],
    'a typed item' => [[[0.5, 2], ['custom', 2]], ['x']],
    'only unknown lines' => [[[null, 1], ['custom', 1]], ['x', 'y']],
]);

it('refuses to send without a weight when a product has none', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    weightAccount($shop);
    $order = weightedOrder($shop, [[0.5, 2], [null, 1]]);
    inShop($shop, fn () => $order->update(['customer_id' => Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'Nino', 'phone' => '+995555111222'])->id]));

    $this->actingAs($owner)->post("/orders/{$order->id}/onway")->assertSessionHasErrors('weight');

    Http::assertNothingSent();
    expect(inShop($shop, fn () => $order->fresh()->tracking_number))->toBeNull();
});

it('sends the picked weight, snapped to a bracket, when a product has none', function () {
    Http::fake(['onway.ge/*' => Http::response(['tracking' => 'OW2'])]);
    [$owner, $shop] = ownerWithShop();
    weightAccount($shop);
    $order = weightedOrder($shop, [[0.5, 2], ['custom', 1]]);
    inShop($shop, fn () => $order->update(['customer_id' => Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'Nino', 'phone' => '+995555111222'])->id]));

    $this->actingAs($owner)->post("/orders/{$order->id}/onway", ['weight' => '0,7'])->assertSessionHas('inertia.flash_data.success');

    Http::assertSent(fn (Request $request): bool => $request['weight'] === '1.00');
});

it('rejects an unreadable picked weight', function (string $weight) {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    weightAccount($shop);
    $order = weightedOrder($shop, [['custom', 1]]);

    $this->actingAs($owner)->post("/orders/{$order->id}/onway", ['weight' => $weight])->assertSessionHasErrors('weight');

    Http::assertNothingSent();
})->with(['text' => 'heavy', 'zero' => '0', 'too big' => '1001']);

it('tells the order page the known weight, or which products have none', function () {
    [$owner, $shop] = ownerWithShop();
    $known = weightedOrder($shop, [[0.3, 2], [0.5, 1]]);
    $unknown = weightedOrder($shop, [[0.3, 1], ['custom', 1]]);

    $this->actingAs($owner)->get("/orders/{$known->id}")->assertInertia(fn ($page) => $page->where('onway.parcelWeight', 5)->where('onway.unweightedItems', []));
    $this->get("/orders/{$unknown->id}")->assertInertia(fn ($page) => $page->where('onway.parcelWeight', null)->has('onway.unweightedItems', 1));
});

it('uses the calculated weight when sending from the order page', function () {
    Http::fake(['onway.ge/*' => Http::response(['tracking' => 'OW1'])]);
    [$owner, $shop] = ownerWithShop();
    weightAccount($shop);
    $order = weightedOrder($shop, [[0.3, 2], [0.5, 1]]);
    inShop($shop, fn () => $order->update(['customer_id' => Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'Nino', 'phone' => '+995555111222'])->id]));

    $this->actingAs($owner)->post("/orders/{$order->id}/onway")->assertSessionHas('inertia.flash_data.success');

    // 0.3 x 2 + 0.5 = 1.1 kg, billed as up to 5.
    Http::assertSent(fn (Request $request): bool => $request['weight'] === '5.00');
});

it('sends a bracket weight whatever the form says', function (string $typed, string $sent) {
    Http::fake(['onway.ge/*' => Http::response(['tracking' => 'OW1'])]);
    [$owner, $shop] = ownerWithShop();
    weightAccount($shop);
    $this->actingAs($owner);
    $payload = ['customer' => ['name' => 'Nino', 'phone' => '555 11 22 33', 'instagram_handle' => ''], 'channel' => 'instagram', 'items' => [['variant_id' => null, 'name' => 'x', 'qty' => 1, 'unit_price' => '10']], 'payment_type' => 'cod', 'courier' => 'onway', 'city' => 'Tbilisi', 'delivery_address' => 'Rustaveli 1', 'delivery' => ['onway' => ['city_id' => 2, 'weight' => $typed]]];
    $this->post('/orders', $payload)->assertSessionHasNoErrors();

    Http::assertSent(fn (Request $request): bool => $request['weight'] === $sent);
})->with([['0.3', '0.50'], ['1', '1.00'], ['3', '5.00'], ['10', '10.00'], ['12,4', '15.00'], ['16', '20.00'], ['40', '50.00'], ['1000', '1000.00']]);

it('refuses to create an order with Onway without a weight', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    weightAccount($shop);

    $this->actingAs($owner)->post('/orders', ['customer' => ['name' => 'Nino', 'phone' => '555 11 22 33', 'instagram_handle' => ''], 'channel' => 'instagram', 'items' => [['variant_id' => null, 'name' => 'x', 'qty' => 1, 'unit_price' => '10']], 'payment_type' => 'cod', 'courier' => 'onway', 'city' => 'Tbilisi', 'delivery_address' => 'Rustaveli 1'])
        ->assertSessionHasErrors('delivery.onway.weight');

    expect(inShop($shop, fn () => Order::count()))->toBe(0);
    Http::assertNothingSent();
});

it('sends phones as the 9-digit local number', function (string $typed, string $sent) {
    Http::fake(['onway.ge/*' => Http::response(['tracking' => 'OW1'])]);
    [$owner, $shop] = ownerWithShop();
    weightAccount($shop);
    $order = weightedOrder($shop, [[0.3, 1]]);
    inShop($shop, fn () => $order->update(['customer_id' => Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'Nino', 'phone' => $typed])->id]));

    $this->actingAs($owner)->post("/orders/{$order->id}/onway")->assertSessionHas('inertia.flash_data.success');

    Http::assertSent(fn (Request $request): bool => $request['to_phone'] === $sent && $request['from_phone'] === '599123456');
})->with([['+995555111222', '555111222'], ['555 11 22 33', '555112233'], ['995555111222', '555111222'], ['0555111222', '555111222']]);

it('refuses to send a buyer phone that is not a 9-digit number', function (string $typed) {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    weightAccount($shop);
    $order = weightedOrder($shop, [[0.3, 1]]);
    inShop($shop, fn () => $order->update(['customer_id' => Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'Nino', 'phone' => $typed])->id]));

    $this->actingAs($owner)->post("/orders/{$order->id}/onway")->assertSessionHasErrors('onway');

    Http::assertNothingSent();
})->with(['too short' => '+99555511', 'abroad' => '+4915112345678']);

it('refuses to send when the pickup phone is not a 9-digit number', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => OnwayAccount::factory()->create(['shop_id' => $shop->id, 'pickup_phone' => '12345']));
    $order = weightedOrder($shop, [[0.3, 1]]);
    inShop($shop, fn () => $order->update(['customer_id' => Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'Nino', 'phone' => '+995555111222'])->id]));

    $this->actingAs($owner)->post("/orders/{$order->id}/onway")->assertSessionHasErrors('onway');

    Http::assertNothingSent();
});
