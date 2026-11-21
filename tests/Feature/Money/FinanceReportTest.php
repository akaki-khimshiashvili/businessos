<?php

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Expense;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shop;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Carbon::setTestNow('2026-11-21 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A delivered order with one line: price and cost per item in tetri.
 */
function deliveredOrder(Shop $shop, string $deliveredAt, int $price, int $cost, int $qty = 1, array $attributes = []): Order
{
    return inShop($shop, function () use ($shop, $deliveredAt, $price, $cost, $qty, $attributes) {
        $order = Order::factory()->delivered(Carbon::parse($deliveredAt))->create([
            'shop_id' => $shop->id,
            'subtotal' => $price * $qty,
            'delivery_fee' => 600,
            'total' => $price * $qty + 600,
            'created_at' => Carbon::parse($deliveredAt)->subDay(),
            ...$attributes,
        ]);
        OrderItem::factory()->create(['shop_id' => $shop->id, 'order_id' => $order->id, 'qty' => $qty, 'unit_price' => $price, 'unit_cost' => $cost, 'product_name' => 'კაბა']);

        return $order;
    });
}

it('computes profit as revenue − product cost − lost delivery on returns − expenses', function () {
    [$owner, $shop] = ownerWithShop();
    deliveredOrder($shop, '2026-11-10 14:00', 10000, 4000, 2, ['discount' => 1000, 'total' => 20000 - 1000 + 600]);
    deliveredOrder($shop, '2026-11-15 14:00', 5000, 2000);
    deliveredOrder($shop, '2026-10-30 14:00', 9900, 1000); // previous month
    inShop($shop, function () use ($shop) {
        Order::factory()->create(['shop_id' => $shop->id, 'status' => OrderStatus::Returned, 'delivery_fee' => 1000, 'created_at' => '2026-11-12', 'updated_at' => '2026-11-14']);
        Order::factory()->create(['shop_id' => $shop->id, 'status' => OrderStatus::Cancelled, 'created_at' => '2026-11-12']);
        Expense::factory()->create(['shop_id' => $shop->id, 'date' => '2026-11-05', 'amount' => 3000]);
        Expense::factory()->create(['shop_id' => $shop->id, 'date' => '2026-10-31', 'amount' => 99999]);
    });

    $this->actingAs($owner)->get('/money')->assertInertia(fn (Assert $page) => $page
        ->component('Money/Index')
        ->where('report.range', 'month')
        ->where('report.summary.revenue', 19000 + 5000)
        ->where('report.summary.productCost', 8000 + 2000)
        ->where('report.summary.returns', 1000)
        ->where('report.summary.expenses', 3000)
        ->where('report.summary.profit', 24000 - 10000 - 1000 - 3000)
        ->where('report.summary.delivered', 2)
        ->where('report.summary.cancelled', 1)
        ->where('report.summary.averageOrder', 12000)
        ->where('report.previous.revenue', 9900)
        ->has('report.series', 30)
        ->where('report.series.9.revenue', 19000)
        ->where('report.series.9.grossProfit', 11000)
        ->where('report.topProducts.0.name', 'კაბა'));
});

it('switches periods and steps back in time', function () {
    [$owner, $shop] = ownerWithShop();
    deliveredOrder($shop, '2026-10-05 14:00', 7000, 3000);

    $this->actingAs($owner)->get('/money?range=month&offset=1')->assertInertia(fn (Assert $page) => $page
        ->where('report.offset', 1)
        ->where('report.isCurrent', false)
        ->where('report.summary.revenue', 7000)
        ->has('report.series', 31));

    $this->actingAs($owner)->get('/money?range=year')->assertInertia(fn (Assert $page) => $page
        ->has('report.series', 12)
        ->where('report.series.9.revenue', 7000));

    $this->actingAs($owner)->get('/money?range=week&offset=-5')->assertInertia(fn (Assert $page) => $page->where('report.offset', 0)->has('report.series', 7));
});

it('tracks cash on delivery still with couriers and the yearly turnover', function () {
    [$owner, $shop] = ownerWithShop();
    deliveredOrder($shop, '2026-11-18 14:00', 10000, 4000, 1, ['payment_type' => PaymentType::Cod, 'payment_status' => PaymentStatus::CodCollectedByCourier]);
    deliveredOrder($shop, '2026-03-01 14:00', 20000, 4000, 1, ['payment_type' => PaymentType::Cod, 'payment_status' => PaymentStatus::CodReceived]);
    inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id, 'status' => OrderStatus::Sent, 'payment_type' => PaymentType::Cod, 'total' => 4500]));

    $this->actingAs($owner)->get('/money')->assertInertia(fn (Assert $page) => $page
        ->where('report.cod.withCouriers', 10600)
        ->where('report.cod.withCouriersOrders', 1)
        ->where('report.cod.inTransit', 4500)
        ->where('report.turnover.amount', 10600 + 20600)
        ->where('report.turnover.limit', 500_000_00)
        ->where('report.pipeline.sent', 1));
});

it('counts orders per channel', function () {
    [$owner, $shop] = ownerWithShop();
    deliveredOrder($shop, '2026-11-10 14:00', 5000, 2000, 1, ['channel' => OrderChannel::Instagram]);
    deliveredOrder($shop, '2026-11-11 14:00', 5000, 2000, 1, ['channel' => OrderChannel::Instagram]);
    deliveredOrder($shop, '2026-11-12 14:00', 5000, 2000, 1, ['channel' => OrderChannel::Viber]);

    $this->actingAs($owner)->get('/money')->assertInertia(fn (Assert $page) => $page
        ->where('report.channels.0', ['channel' => 'instagram', 'orders' => 2, 'revenue' => 10000])
        ->where('report.channels.1.channel', 'viber'));
});

it('only counts the current shop', function () {
    [$owner] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    deliveredOrder($otherShop, '2026-11-10 14:00', 99900, 1000);

    $this->actingAs($owner)->get('/money')->assertInertia(fn (Assert $page) => $page
        ->where('report.summary.revenue', 0)
        ->where('report.turnover.amount', 0)
        ->has('report.channels', 0));
});

it('is owner-only', function () {
    [, $shop] = ownerWithShop();

    $this->actingAs(staffOf($shop))->get('/money')->assertForbidden();
});
