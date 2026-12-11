<?php

use App\Enums\Courier;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shop;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @param  array<string, mixed>  $attributes
 */
function boardOrder(Shop $shop, array $attributes = [], ?Customer $customer = null): Order
{
    return inShop($shop, function () use ($shop, $attributes, $customer): Order {
        $customer ??= Customer::factory()->create(['shop_id' => $shop->id]);
        $order = Order::factory()->create(['shop_id' => $shop->id, 'customer_id' => $customer->id, ...$attributes]);
        OrderItem::factory()->create(['order_id' => $order->id, 'shop_id' => $shop->id, 'product_name' => 'შავი კაბა', 'variant_label' => 'M', 'qty' => 1, 'unit_price' => 4500, 'unit_cost' => 2000]);

        return $order;
    });
}

it('lists active orders newest first with a count per status', function () {
    [$owner, $shop] = ownerWithShop();
    $older = boardOrder($shop, ['number' => 1, 'status' => OrderStatus::Confirmed, 'created_at' => now()->subDay()]);
    $newer = boardOrder($shop, ['number' => 2, 'status' => OrderStatus::New]);
    boardOrder($shop, ['number' => 3, 'status' => OrderStatus::Delivered, 'payment_status' => PaymentStatus::CodReceived, 'delivered_at' => now()]);

    $this->actingAs($owner)->get('/orders')->assertInertia(fn (Assert $page) => $page
        ->component('Orders/Index')
        ->has('list.data', 2)
        ->where('list.data.0.id', $newer->id)
        ->where('list.data.1.id', $older->id)
        ->where('list.data.0.summary', 'შავი კაბა (M)')
        ->where('counts.active', 2)
        ->where('counts.all', 3)
        ->where('counts.delivered', 0)
        ->where('counts.history', 1));
});

it('keeps delivered orders in the list until their money arrives, then moves them to history', function () {
    [$owner, $shop] = ownerWithShop();
    $open = boardOrder($shop, ['status' => OrderStatus::Packed]);
    $cashWithCourier = boardOrder($shop, ['status' => OrderStatus::Delivered, 'payment_status' => PaymentStatus::CodCollectedByCourier, 'delivered_at' => now()]);
    $cashReceived = boardOrder($shop, ['status' => OrderStatus::Delivered, 'payment_status' => PaymentStatus::CodReceived, 'delivered_at' => now()]);
    $transferPaid = boardOrder($shop, ['status' => OrderStatus::Delivered, 'payment_type' => PaymentType::BankTransfer, 'payment_status' => PaymentStatus::Paid, 'delivered_at' => now()]);

    $ids = fn (string $query): array => array_column($this->actingAs($owner)->get('/orders?'.$query)->viewData('page')['props']['list']['data'], 'id');

    expect($ids(''))->toEqualCanonicalizing([$open->id, $cashWithCourier->id])
        ->and($ids('status=delivered'))->toBe([$cashWithCourier->id])
        ->and($ids('status=history'))->toEqualCanonicalizing([$cashReceived->id, $transferPaid->id])
        ->and($ids('status=all'))->toHaveCount(4);

    $this->actingAs($owner)->get('/orders')->assertInertia(fn (Assert $page) => $page
        ->where('counts.active', 2)
        ->where('counts.delivered', 1)
        ->where('counts.history', 2)
        ->where('counts.all', 4));
});

it('finds orders by number, phone or buyer name', function () {
    [$owner, $shop] = ownerWithShop();
    $nino = inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'ნინო ბერიძე', 'phone' => '+995555111222']));
    $order = boardOrder($shop, ['number' => 128], $nino);
    // A fixed phone with no "128" in it, so only the first order matches.
    boardOrder($shop, ['number' => 7], inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'გიორგი კაპანაძე', 'phone' => '+995577999000'])));

    foreach (['#128', '128', '555 11 12', 'ნინო'] as $query) {
        $this->actingAs($owner)->get('/orders?status=all&q='.urlencode($query))->assertInertia(fn (Assert $page) => $page
            ->has('list.data', 1)
            ->where('list.data.0.id', $order->id));
    }
});

it('treats "#777" as an order number only, while a bare 777 may also be part of a phone', function () {
    [$owner, $shop] = ownerWithShop();
    $order = boardOrder($shop, ['number' => 777], inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id, 'phone' => '+995555000111'])));
    boardOrder($shop, ['number' => 30], inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id, 'phone' => '+995577777700'])));

    $this->actingAs($owner)->get('/orders?status=all&q='.urlencode('#777'))->assertInertia(fn (Assert $page) => $page
        ->has('list.data', 1)
        ->where('list.data.0.id', $order->id));

    $this->get('/orders?status=all&q=777')->assertInertia(fn (Assert $page) => $page->has('list.data', 2));
});

it('filters by status, payment, courier and period', function () {
    [$owner, $shop] = ownerWithShop();
    $waiting = boardOrder($shop, ['payment_type' => PaymentType::BankTransfer, 'payment_status' => PaymentStatus::Unpaid, 'courier' => Courier::Manual]);
    $withCourier = boardOrder($shop, ['status' => OrderStatus::Delivered, 'payment_status' => PaymentStatus::CodCollectedByCourier, 'delivered_at' => now()]);
    $old = boardOrder($shop, ['status' => OrderStatus::Sent, 'created_at' => now()->subDays(40)]);

    // The "waiting for transfer" tile counts open transfers and payment links whose money has not arrived.
    $this->actingAs($owner)->get('/orders')->assertInertia(fn (Assert $page) => $page->where('counts.awaiting', 1));

    $ids = fn (string $query): array => $this->actingAs($owner)->get('/orders?'.$query)->viewData('page')['props']['list']['data'];

    expect(array_column($ids('status=all&payment=awaiting'), 'id'))->toBe([$waiting->id])
        ->and(array_column($ids('status=all&payment=with_courier'), 'id'))->toBe([$withCourier->id])
        ->and(array_column($ids('status=all&courier=manual'), 'id'))->toBe([$waiting->id])
        ->and(array_column($ids('status=sent'), 'id'))->toBe([$old->id])
        ->and(array_column($ids('status=all&period=month'), 'id'))->toEqualCanonicalizing([$waiting->id, $withCourier->id]);
});

it('sorts the list by a column in either direction', function () {
    [$owner, $shop] = ownerWithShop();
    $customer = fn (string $name): Customer => inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id, 'name' => $name]));
    $cheap = boardOrder($shop, ['number' => 3, 'total' => 1000, 'status' => OrderStatus::Packed, 'created_at' => now()->subDays(2)], $customer('ბექა'));
    $pricey = boardOrder($shop, ['number' => 1, 'total' => 9000, 'status' => OrderStatus::New, 'created_at' => now()], $customer('ანა'));
    $middle = boardOrder($shop, ['number' => 2, 'total' => 5000, 'status' => OrderStatus::Sent, 'created_at' => now()->subDay()], $customer('გია'));
    inShop($shop, fn () => OrderItem::factory()->create(['order_id' => $middle->id, 'shop_id' => $shop->id, 'qty' => 4]));

    $ids = fn (string $query): array => array_column($this->actingAs($owner)->get('/orders?'.$query)->viewData('page')['props']['list']['data'], 'id');

    expect($ids(''))->toBe([$pricey->id, $middle->id, $cheap->id])
        ->and($ids('sort=date&dir=asc'))->toBe([$cheap->id, $middle->id, $pricey->id])
        ->and($ids('sort=number&dir=asc'))->toBe([$pricey->id, $middle->id, $cheap->id])
        ->and($ids('sort=total&dir=desc'))->toBe([$pricey->id, $middle->id, $cheap->id])
        ->and($ids('sort=total&dir=asc'))->toBe([$cheap->id, $middle->id, $pricey->id])
        ->and($ids('sort=customer&dir=asc'))->toBe([$pricey->id, $cheap->id, $middle->id])
        ->and($ids('sort=items&dir=desc'))->toBe([$middle->id, $pricey->id, $cheap->id])
        // Along the order's path, not alphabetically: new, packed, sent.
        ->and($ids('sort=status&dir=asc'))->toBe([$pricey->id, $cheap->id, $middle->id]);

    $this->actingAs($owner)->get('/orders?sort=total&dir=asc')->assertInertia(fn (Assert $page) => $page
        ->where('filters.sort', 'total')
        ->where('filters.dir', 'asc'));
    $this->actingAs($owner)->get('/orders?sort=password')->assertSessionHasErrors('sort');
});

it('shows profit to the owner only', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $order = boardOrder($shop, ['subtotal' => 4500, 'discount' => 0, 'delivery_fee' => 600, 'total' => 5100]);

    $this->actingAs($owner)->get("/orders/{$order->id}")->assertInertia(fn (Assert $page) => $page
        ->component('Orders/Show')
        ->where('order.profit', 2500)
        ->where('order.cost', 2000)
        ->where('canDelete', true)
        ->where('order.transitions', ['confirmed', 'packed', 'sent', 'delivered', 'cancelled']));

    $this->actingAs($staff)->get("/orders/{$order->id}")->assertInertia(fn (Assert $page) => $page
        ->where('order.profit', null)
        ->where('order.cost', null)
        ->where('canDelete', false)
        ->where('canEdit', true));
});

it('fills the buyer messages with the order, tracking number and bank details', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['name' => 'ნინოს ბუტიკი', 'settings' => ['payment_details' => 'TBC GE00TB0000000000000000']]);
    $nino = inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'ნინო ბერიძე']));
    $transfer = boardOrder($shop, ['number' => 128, 'payment_type' => PaymentType::BankTransfer, 'total' => 5100], $nino);
    $sent = boardOrder($shop, ['number' => 129, 'status' => OrderStatus::Sent, 'tracking_number' => 'TG55501234'], $nino);

    $messages = fn (Order $order): array => collect($this->actingAs($owner)->get("/orders/{$order->id}")->viewData('page')['props']['order']['messages']['ka'])->keyBy('key')->all();

    $forTransfer = $messages($transfer);
    expect($forTransfer['payment']['suggested'])->toBeTrue()
        ->and($forTransfer['payment']['text'])->toContain('გამარჯობა, ნინო!')->toContain('#128')->toContain('51 ₾')->toContain('GE00TB0000000000000000')
        ->and($forTransfer['confirmed']['text'])->toContain('შავი კაბა (M) — 45 ₾');

    $forSent = $messages($sent);
    expect($forSent)->not->toHaveKey('payment')
        ->and($forSent['sent']['suggested'])->toBeTrue()
        ->and($forSent['sent']['text'])->toContain('TG55501234');
});

it('suggests customers while typing the buyer, only from this shop', function () {
    [$owner, $shop] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'ნინო ბერიძე', 'phone' => '+995555111222']));
    inShop($otherShop, fn () => Customer::factory()->create(['shop_id' => $otherShop->id, 'name' => 'ნინო სხვა']));

    $this->actingAs($owner)->getJson('/customers/lookup?q=ნინო')
        ->assertOk()
        ->assertJsonCount(1, 'customers')
        ->assertJsonPath('customers.0.name', 'ნინო ბერიძე')
        ->assertJsonPath('customers.0.phone', '555 11 12 22');
});

it('links order history on the customer page and offers a new order', function () {
    [$owner, $shop] = ownerWithShop();
    $nino = inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id]));
    $order = boardOrder($shop, [], $nino);

    $this->actingAs($owner)->get("/customers/{$nino->id}")->assertInertia(fn (Assert $page) => $page
        ->where('orders.0.id', $order->id)
        ->where('canCreateOrder', true));

    $this->actingAs($owner)->get("/orders/new?customer={$nino->id}")->assertInertia(fn (Assert $page) => $page
        ->component('Orders/Edit')
        ->where('draft.customer.id', $nino->id));
});
