<?php

use App\Enums\Courier;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Customer;
use App\Models\OnwayAccount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shop;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
| Sending an order to Onway.ge from the order page, and calling it back.
*/

/**
 * A confirmed cash-on-delivery order of 96.00 (2 × 45.00 + 6.00 delivery) for a buyer with an address.
 *
 * @param  array<string, mixed>  $attributes
 */
function onwayOrder(Shop $shop, array $attributes = []): Order
{
    return inShop($shop, function () use ($shop, $attributes): Order {
        $customer = Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'Mariam Gelashvili', 'phone' => '+995555111222']);
        $order = Order::factory()->create([
            'shop_id' => $shop->id,
            'customer_id' => $customer->id,
            'number' => 128,
            'status' => OrderStatus::Confirmed,
            'payment_type' => PaymentType::Cod,
            'subtotal' => 9000,
            'delivery_fee' => 600,
            'total' => 9600,
            'courier' => Courier::Manual,
            'city' => 'ბათუმი',
            'delivery_address' => 'ჭავჭავაძის 5',
            ...$attributes,
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'shop_id' => $shop->id, 'variant_id' => null, 'product_name' => 'შავი კაბა', 'qty' => 2, 'unit_price' => 4500]);

        return $order;
    });
}

function connectOnway(Shop $shop): OnwayAccount
{
    return inShop($shop, fn () => OnwayAccount::factory()->create(['shop_id' => $shop->id, 'username' => 'nino-shop', 'api_key' => 'secret-key-123']));
}

function freshOrder(Shop $shop, Order $order): Order
{
    return inShop($shop, fn () => $order->fresh());
}

it('sends a cash-on-delivery order with the exact fields and marks it with the courier', function () {
    Http::fake(['onway.ge/*' => Http::response(['status' => true, 'tracking' => 'OW123456'])]);
    [$owner, $shop] = ownerWithShop();
    connectOnway($shop);
    $order = onwayOrder($shop);

    $this->actingAs($owner)->post("/orders/{$order->id}/onway", ['weight' => '3'])->assertSessionHas('inertia.flash_data.success');

    Http::assertSent(function (Request $request): bool {
        expect($request->url())->toBe('https://onway.ge/index.php?route=api/order/add')
            ->and($request->hasHeader('Content-Type', 'application/json'))->toBeTrue()
            ->and($request->data())->toBe([
                'username' => 'nino-shop',
                'key' => 'secret-key-123',
                'from_city_id' => 1,
                'from_name' => 'Nino Beridze',
                'from_phone' => '599123456',
                'from_address' => 'რუსთაველის 12',
                'to_city_id' => 2,
                'to_name' => 'Mariam Gelashvili',
                'to_phone' => '555111222',
                'to_address' => 'ჭავჭავაძის 5',
                'payment' => 3,
                'payer' => 3,
                'weight' => '5.00',
                'quantity' => 2,
                'service_level' => 1,
                'order_number' => '128',
                'order_detail' => 'შავი კაბა × 2',
                'brittle' => 0,
                'receiver_shipprice_pay' => 0,
                'order_price' => '96.00',
            ]);

        return true;
    });

    $order = freshOrder($shop, $order);
    expect($order->courier)->toBe(Courier::Onway)
        ->and($order->tracking_number)->toBe('OW123456')
        ->and($order->courier_status)->toBe('submitted')
        ->and($order->status)->toBe(OrderStatus::Sent);
    expect(inShop($shop, fn () => $order->events()->where('type', 'sent_to_onway')->count()))->toBe(1);
});

it('sends a prepaid order with the sender paying and nothing to collect', function () {
    Http::fake(['onway.ge/*' => Http::response(['data' => ['tracking_number' => 'OW777']])]);
    [$owner, $shop] = ownerWithShop();
    connectOnway($shop);
    $order = onwayOrder($shop, ['payment_type' => PaymentType::BankTransfer, 'payment_status' => PaymentStatus::Paid, 'status' => OrderStatus::Packed]);

    $this->actingAs($owner)->post("/orders/{$order->id}/onway", ['weight' => '3']);

    Http::assertSent(fn (Request $request): bool => $request['payment'] === 1
        && $request['payer'] === 1
        && ! array_key_exists('order_price', $request->data())
        && $request['username'] === 'nino-shop'
        && $request['key'] === 'secret-key-123');
    expect(freshOrder($shop, $order))->tracking_number->toBe('OW777')->status->toBe(OrderStatus::Sent);
});

it('only saves the tracking number when the order is not ready to move to with courier', function () {
    Http::fake(['onway.ge/*' => Http::response(['tracking' => 'OW9'])]);
    [$owner, $shop] = ownerWithShop();
    connectOnway($shop);
    $order = onwayOrder($shop, ['status' => OrderStatus::New]);

    $this->actingAs($owner)->post("/orders/{$order->id}/onway", ['weight' => '3'])->assertSessionHas('inertia.flash_data.success');

    expect(freshOrder($shop, $order))->tracking_number->toBe('OW9')->status->toBe(OrderStatus::New);
});

it('leaves the order untouched when Onway answers in a shape we cannot read', function () {
    Http::fake(['onway.ge/*' => Http::response(['ok' => 'maybe'])]);
    [$owner, $shop] = ownerWithShop();
    connectOnway($shop);
    $order = onwayOrder($shop);

    $this->actingAs($owner)->post("/orders/{$order->id}/onway", ['weight' => '3'])->assertSessionHas('inertia.flash_data.error');

    $order = freshOrder($shop, $order);
    expect($order->tracking_number)->toBeNull()->and($order->status)->toBe(OrderStatus::Confirmed)->and($order->courier)->toBe(Courier::Manual);
    expect(inShop($shop, fn () => $order->events()->count()))->toBe(0);
});

it('leaves the order untouched when Onway refuses it', function () {
    Http::fake(['onway.ge/*' => Http::response(['error' => 'Unknown city'], 200)]);
    [$owner, $shop] = ownerWithShop();
    connectOnway($shop);
    $order = onwayOrder($shop);

    $this->actingAs($owner)->post("/orders/{$order->id}/onway", ['weight' => '3'])
        ->assertSessionHas('inertia.flash_data.error', fn (string $message): bool => str_contains($message, 'Unknown city') && ! str_contains($message, 'secret-key-123'));

    expect(freshOrder($shop, $order))->tracking_number->toBeNull()->status->toBe(OrderStatus::Confirmed);
});

it('refuses an order that cannot be delivered', function (array $attributes) {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    connectOnway($shop);
    $order = onwayOrder($shop, $attributes);

    $this->actingAs($owner)->post("/orders/{$order->id}/onway", ['weight' => '3'])->assertSessionHasErrors('onway');

    Http::assertNothingSent();
    expect(freshOrder($shop, $order)->courier)->toBe(Courier::Manual);
})->with([
    'a pickup order' => [['is_pickup' => true]],
    'fulfilled elsewhere' => [['fulfilled_elsewhere' => true]],
    'no address' => [['delivery_address' => null]],
    'already has a tracking number' => [['tracking_number' => 'X1']],
    'delivered' => [['status' => OrderStatus::Delivered]],
]);

it('refuses when the buyer has no phone', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    connectOnway($shop);
    $order = onwayOrder($shop);
    inShop($shop, fn () => $order->customer->update(['phone' => null]));

    $this->actingAs($owner)->post("/orders/{$order->id}/onway", ['weight' => '3'])->assertSessionHasErrors('onway');

    Http::assertNothingSent();
});

it('refuses when the shop has no Onway account', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    $order = onwayOrder($shop);

    $this->actingAs($owner)->post("/orders/{$order->id}/onway", ['weight' => '3'])->assertSessionHasErrors('onway');

    Http::assertNothingSent();
});

it('cancels the Onway delivery and keeps the order status', function () {
    Http::fake(['onway.ge/*' => Http::response(['status' => true])]);
    [$owner, $shop] = ownerWithShop();
    connectOnway($shop);
    $order = onwayOrder($shop, ['courier' => Courier::Onway, 'tracking_number' => 'OW123456', 'courier_status' => 'submitted', 'status' => OrderStatus::Sent]);

    $this->actingAs($owner)->delete("/orders/{$order->id}/onway")->assertSessionHas('inertia.flash_data.success');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://onway.ge/index.php?route=api/order/cancellation'
        && $request['tracking'] === 'OW123456'
        && $request['order_number'] === '128'
        && $request['username'] === 'nino-shop');
    $order = freshOrder($shop, $order);
    expect($order->courier_status)->toBe('cancelled')->and($order->status)->toBe(OrderStatus::Sent);
    expect(inShop($shop, fn () => $order->events()->where('type', 'onway_cancelled')->count()))->toBe(1);
});

it('keeps the delivery when Onway refuses to cancel it', function () {
    Http::fake(['onway.ge/*' => Http::response(['error' => 'Already picked up'])]);
    [$owner, $shop] = ownerWithShop();
    connectOnway($shop);
    $order = onwayOrder($shop, ['courier' => Courier::Onway, 'tracking_number' => 'OW1', 'courier_status' => 'submitted', 'status' => OrderStatus::Sent]);

    $this->actingAs($owner)->delete("/orders/{$order->id}/onway")->assertSessionHas('inertia.flash_data.error');

    expect(freshOrder($shop, $order)->courier_status)->toBe('submitted');
});

it('does not cancel an order that is not with Onway', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    connectOnway($shop);
    $order = onwayOrder($shop);

    $this->actingAs($owner)->delete("/orders/{$order->id}/onway")->assertSessionHasErrors('onway');

    Http::assertNothingSent();
});

it('does not touch another shop’s order', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    connectOnway($shop);
    [, $other] = ownerWithShop();
    $foreign = onwayOrder($other);

    $this->actingAs($owner)->post("/orders/{$foreign->id}/onway")->assertNotFound();
    $this->delete("/orders/{$foreign->id}/onway")->assertNotFound();

    Http::assertNothingSent();
});

it('tells the order page whether Onway is connected', function () {
    [$owner, $shop] = ownerWithShop();
    $order = onwayOrder($shop);

    $this->actingAs($owner)->get("/orders/{$order->id}")->assertInertia(fn ($page) => $page->where('onway.connected', false));

    connectOnway($shop);

    $this->get("/orders/{$order->id}")->assertInertia(fn ($page) => $page->where('onway.connected', true));
});
