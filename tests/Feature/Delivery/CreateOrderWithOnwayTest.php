<?php

use App\Enums\Courier;
use App\Enums\OrderStatus;
use App\Models\OnwayAccount;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Pressing "Create order" with Onway.ge picked saves the order and sends it to Onway in one go.
*/

function shopOrders(Shop $shop): int
{
    return inShop($shop, fn () => Order::query()->count());
}

function activeOnway(Shop $shop): void
{
    inShop($shop, fn () => OnwayAccount::factory()->create(['shop_id' => $shop->id, 'username' => 'nino-shop', 'api_key' => 'secret-key-123']));
}

it('saves the order and sends it to Onway with the weight, fragile flag, city and address from the form', function () {
    Http::fake(['onway.ge/*' => Http::response(['tracking' => 'OW555'])]);
    [$owner, $shop] = ownerWithShop();
    activeOnway($shop);

    $response = $this->actingAs($owner)->post('/orders', onwayCreatePayload(['confirm' => true]));

    $order = inShop($shop, fn () => Order::query()->firstOrFail());
    $response->assertRedirect("/orders/{$order->id}")->assertSessionHas('inertia.flash_data.success');
    expect($order->courier)->toBe(Courier::Onway)
        ->and($order->tracking_number)->toBe('OW555')
        ->and($order->status)->toBe(OrderStatus::Sent);

    Http::assertSent(function (Request $request) use ($order): bool {
        expect($request->url())->toBe('https://onway.ge/index.php?route=api/order/add')
            ->and($request['username'])->toBe('nino-shop')
            ->and($request['key'])->toBe('secret-key-123')
            ->and($request['to_city_id'])->toBe(2)
            ->and($request['from_city_id'])->toBe(1)
            ->and($request)->not->toHaveKey('to_city')
            ->and($request['to_address'])->toBe('ჭავჭავაძის 5')
            ->and($request['to_name'])->toBe('ნინო ბერიძე')
            ->and($request['to_phone'])->toBe('555123456')
            ->and($request['weight'])->toBe('5.00')
            ->and($request['brittle'])->toBe(1)
            ->and($request['payment'])->toBe(3)
            ->and($request['payer'])->toBe(3)
            ->and($request['order_price'])->toBe('36.00')
            ->and($request['order_number'])->toBe((string) $order->number);

        return true;
    });
});

it('does not charge the buyer when the order is already paid', function () {
    Http::fake(['onway.ge/*' => Http::response(['tracking' => 'OW1'])]);
    [$owner, $shop] = ownerWithShop();
    activeOnway($shop);

    $this->actingAs($owner)->post('/orders', onwayCreatePayload(['payment_type' => 'bank_transfer', 'paid' => true, 'delivery' => ['onway' => ['city_id' => 2, 'weight' => '1', 'brittle' => false]]]));

    Http::assertSent(fn (Request $request): bool => $request['payer'] === 1 && $request['brittle'] === 0 && $request['weight'] === '1.00' && ! array_key_exists('order_price', $request->data()));
});

it('refuses an order that misses what Onway needs, without saving it or calling Onway', function (array $overrides, string $errorKey) {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    activeOnway($shop);

    $this->actingAs($owner)->post('/orders', onwayCreatePayload($overrides))->assertSessionHasErrors($errorKey);

    expect(shopOrders($shop))->toBe(0);
    Http::assertNothingSent();
})->with([
    'no phone' => [['customer' => ['name' => 'ნინო', 'phone' => '', 'instagram_handle' => '']], 'customer.phone'],
    'no city' => [['city' => ''], 'city'],
    'no address' => [['delivery_address' => ''], 'delivery_address'],
    'no weight' => [['delivery' => ['onway' => ['city_id' => 2, 'weight' => '', 'brittle' => false]]], 'delivery.onway.weight'],
    'zero weight' => [['delivery' => ['onway' => ['city_id' => 2, 'weight' => '0', 'brittle' => false]]], 'delivery.onway.weight'],
    'too heavy' => [['delivery' => ['onway' => ['city_id' => 2, 'weight' => '1001', 'brittle' => false]]], 'delivery.onway.weight'],
    'weight is not a number' => [['delivery' => ['onway' => ['city_id' => 2, 'weight' => 'heavy', 'brittle' => false]]], 'delivery.onway.weight'],
]);

it('keeps the order without the courier when Onway refuses it, and the order page offers to send it again', function () {
    Http::fake(['onway.ge/*' => Http::response(['error' => 'Unknown city'])]);
    [$owner, $shop] = ownerWithShop();
    activeOnway($shop);

    $response = $this->actingAs($owner)->post('/orders', onwayCreatePayload());

    $order = inShop($shop, fn () => Order::query()->firstOrFail());
    $response->assertRedirect("/orders/{$order->id}")
        ->assertSessionHas('inertia.flash_data.error', fn (string $message): bool => str_contains($message, 'Unknown city') && ! str_contains($message, 'secret-key-123'));
    expect($order->courier)->toBeNull()->and($order->tracking_number)->toBeNull();

    $this->get("/orders/{$order->id}")->assertInertia(fn (Assert $page) => $page
        ->where('order.courier', null)
        ->where('order.trackingNumber', null)
        ->where('onway.connected', true));
});

it('refuses Onway when the shop has no active Onway account', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/orders', onwayCreatePayload())->assertSessionHasErrors('courier');

    expect(shopOrders($shop))->toBe(0);
    Http::assertNothingSent();
});

it('leaves other couriers alone', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    activeOnway($shop);

    $this->actingAs($owner)->post('/orders', onwayCreatePayload([
        'courier' => 'manual', 'city' => '', 'delivery_address' => '', 'customer' => ['name' => 'ნინო', 'phone' => '', 'instagram_handle' => ''], 'delivery' => null,
    ]))->assertSessionHasNoErrors();

    $order = inShop($shop, fn () => Order::query()->firstOrFail());
    expect($order->courier)->toBe(Courier::Manual)->and($order->tracking_number)->toBeNull();
    Http::assertNothingSent();
});

it('offers Onway on the new order form only when connected, and picks it by default', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->get('/orders/new')->assertInertia(fn (Assert $page) => $page
        ->where('deliveryServices', fn ($services) => collect($services)->pluck('courier')->all() === ['manual'])
        ->where('draft.courier', Courier::Manual->value));

    inShop($shop, fn () => OnwayAccount::factory()->create(['shop_id' => $shop->id]));

    $this->get('/orders/new')->assertInertia(fn (Assert $page) => $page
        ->where('deliveryServices', fn ($services) => collect($services)->pluck('courier')->all() === ['manual', 'onway'])
        ->has('deliveryServices.1.options.cities', 1598)
        ->where('draft.courier', Courier::Onway->value));
});

it('tells the form which services send on create, so it can switch "Confirm now" on for them', function () {
    [$owner, $shop] = ownerWithShop();
    activeOnway($shop);

    $this->actingAs($owner)->get('/orders/new')->assertInertia(fn (Assert $page) => $page
        ->where('deliveryServices.0.courier', 'manual')->where('deliveryServices.0.sendsOnCreate', false)
        ->where('deliveryServices.1.courier', 'onway')->where('deliveryServices.1.sendsOnCreate', true));
});

it('keeps the order as new and does not call Onway when confirming fails for lack of stock', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    activeOnway($shop);
    $variant = inShop($shop, fn () => ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => Product::factory()->create(['shop_id' => $shop->id])->id, 'stock_qty' => 1]));

    $response = $this->actingAs($owner)->post('/orders', onwayCreatePayload([
        'confirm' => true,
        'items' => [['variant_id' => $variant->id, 'qty' => 2, 'unit_price' => '45']],
    ]));

    $order = inShop($shop, fn () => Order::query()->sole());
    $response->assertRedirect(route('orders.show', $order))->assertSessionHasErrors('stock');
    expect($order->status)->toBe(OrderStatus::New)
        ->and($order->courier)->toBeNull()
        ->and($order->tracking_number)->toBeNull()
        ->and(inShop($shop, fn () => $variant->fresh())->stock_qty)->toBe(1);
    Http::assertNothingSent();
});
