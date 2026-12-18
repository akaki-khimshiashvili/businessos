<?php

use App\Enums\Courier;
use App\Models\Customer;
use App\Models\OnwayAccount;
use App\Models\Order;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Delivery services are switched off with config/features.php (DELIVERY_SERVICES_ENABLED); the tests run with it on, so
| these flip it off and check that everything about couriers disappears while old orders stay readable.
*/

beforeEach(function () {
    config(['features.delivery_services' => false]);
});

it('hides the delivery row and shares the switch on the More page', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/more')->assertOk()->assertInertia(fn (Assert $page) => $page->where('features.deliveryServices', false));
});

it('answers 404 for the delivery settings and the Onway order actions', function () {
    [$owner, $shop] = ownerWithShop();
    $order = inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id, 'customer_id' => Customer::factory()->create(['shop_id' => $shop->id])->id]));

    $this->actingAs($owner);
    $this->get('/settings/delivery')->assertNotFound();
    $this->put('/settings/delivery', [])->assertNotFound();
    $this->post("/orders/{$order->id}/onway")->assertNotFound();
    $this->delete("/orders/{$order->id}/onway")->assertNotFound();
});

it('gives the order form no courier choice', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => OnwayAccount::factory()->create(['shop_id' => $shop->id]));

    $this->actingAs($owner)->get('/orders/new')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('deliveryServices', [])
        ->where('draft.courier', null));
});

it('saves a new order without a courier and calls nobody, even when Onway is submitted', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => OnwayAccount::factory()->create(['shop_id' => $shop->id]));

    $this->actingAs($owner)->post('/orders', onwayCreatePayload())->assertSessionHasNoErrors();

    $order = inShop($shop, fn () => Order::query()->sole());
    expect($order->courier)->toBeNull()->and($order->tracking_number)->toBeNull();
    Http::assertNothingSent();
});

it('keeps the courier of an existing order, shows it, and keeps it when the order is edited', function () {
    [$owner, $shop] = ownerWithShop();
    $order = inShop($shop, fn () => Order::factory()->create([
        'shop_id' => $shop->id,
        'customer_id' => Customer::factory()->create(['shop_id' => $shop->id])->id,
        'courier' => Courier::Onway,
        'tracking_number' => 'OW777',
    ]));

    $this->actingAs($owner)->get("/orders/{$order->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('order.courier', 'onway')->where('order.trackingNumber', 'OW777'));

    $this->put("/orders/{$order->id}", onwayCreatePayload(['courier' => null, 'delivery' => []]))->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => $order->fresh())->courier)->toBe(Courier::Onway);
});
