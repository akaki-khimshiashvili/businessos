<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\StockAlertNotification;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Everything that depends on an order's status must follow it, whichever way the order moves:
| the shelf, the buyer's totals, the cash on delivery, the delivery date, the Money screen and the lists.
*/

const START_STOCK = 10;
const ORDERED_QTY = 2;

/**
 * A new cash-on-delivery order for 2 × one size (10 on the shelf), 2 × 45 ₾ + 6 ₾ delivery, for a fresh buyer.
 *
 * @return array{order: Order, variant: ProductVariant, customer: Customer}
 */
function trackedOrder(Shop $shop, PaymentType $payment = PaymentType::Cod): array
{
    return inShop($shop, function () use ($shop, $payment): array {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'sell_price' => 4500, 'cost_price' => 2000]);
        $variant = ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'stock_qty' => START_STOCK]);
        $customer = Customer::factory()->create(['shop_id' => $shop->id, 'total_spent' => 0, 'refused_count' => 0]);
        $order = Order::factory()->create([
            'shop_id' => $shop->id,
            'customer_id' => $customer->id,
            'payment_type' => $payment,
            'subtotal' => 9000,
            'discount' => 0,
            'delivery_fee' => 600,
            'total' => 9600,
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'shop_id' => $shop->id, 'variant_id' => $variant->id, 'qty' => ORDERED_QTY, 'unit_price' => 4500, 'unit_cost' => 2000]);

        return ['order' => $order, 'variant' => $variant, 'customer' => $customer];
    });
}

function moveTracked(User $user, Order $order, OrderStatus $to): void
{
    test()->actingAs($user)
        ->patch("/orders/{$order->id}/status", ['status' => $to->value])
        ->assertSessionHasNoErrors();
}

/**
 * Checks every dependent value against the status the order is in now.
 *
 * @param  array{order: Order, variant: ProductVariant, customer: Customer}  $tracked
 */
function assertConsistent(Shop $shop, array $tracked, OrderStatus $expected, string $context): void
{
    [$order, $variant, $customer] = inShop($shop, fn (): array => [$tracked['order']->fresh(), $tracked['variant']->fresh(), $tracked['customer']->fresh()]);

    expect($order->status)->toBe($expected, "status after {$context}")
        ->and($variant->stock_qty)->toBe($expected->holdsStock() ? START_STOCK - ORDERED_QTY : START_STOCK, "stock after {$context}")
        ->and($customer->total_spent)->toBe($expected === OrderStatus::Delivered ? $order->total : 0, "customer spent after {$context}")
        ->and($customer->refused_count)->toBe($expected === OrderStatus::Returned ? 1 : 0, "customer refusals after {$context}");

    if ($expected === OrderStatus::Delivered) {
        expect($order->delivered_at)->not->toBeNull("delivery date after {$context}");
    } elseif ($expected !== OrderStatus::Returned) {
        expect($order->delivered_at)->toBeNull("delivery date after {$context}");
    }

    if ($order->payment_type === PaymentType::Cod) {
        // The courier holds the buyer's cash exactly while the order counts as delivered (until the shop marks it received).
        expect($order->payment_status)->toBe($expected === OrderStatus::Delivered ? PaymentStatus::CodCollectedByCourier : PaymentStatus::Unpaid, "cash on delivery after {$context}");
    }
}

/**
 * The quickest way from "new" to a status, using allowed moves only.
 *
 * @return list<OrderStatus>
 */
function pathTo(OrderStatus $status): array
{
    return match ($status) {
        OrderStatus::New => [],
        OrderStatus::Returned => [OrderStatus::Sent, OrderStatus::Returned],
        default => [$status],
    };
}

it('keeps stock, the buyer, the payment and the delivery date right for every possible move', function () {
    [$owner, $shop] = ownerWithShop();
    $checked = 0;

    foreach (OrderStatus::cases() as $from) {
        foreach ($from->transitions() as $to) {
            $tracked = trackedOrder($shop);
            $order = $tracked['order'];

            foreach (pathTo($from) as $step) {
                moveTracked($owner, $order, $step);
            }

            assertConsistent($shop, $tracked, $from, "reaching {$from->value}");

            $eventsBefore = inShop($shop, fn () => $order->events()->count());
            moveTracked($owner, $order, $to);

            assertConsistent($shop, $tracked, $to, "{$from->value} → {$to->value}");
            expect(inShop($shop, fn () => $order->events()->count()))->toBe($eventsBefore + 1, "one timeline entry for {$from->value} → {$to->value}");

            $checked++;
        }
    }

    // Every allowed move of every status was walked.
    expect($checked)->toBe(array_sum(array_map(fn (OrderStatus $status): int => count($status->transitions()), OrderStatus::cases())));
});

it('stays consistent over a long run of random moves, back and forth', function () {
    [$owner, $shop] = ownerWithShop();
    $tracked = trackedOrder($shop);
    mt_srand(4);
    $current = OrderStatus::New;

    for ($move = 1; $move <= 40; $move++) {
        $options = $current->transitions();
        $to = $options[mt_rand(0, count($options) - 1)];

        moveTracked($owner, $tracked['order'], $to);
        assertConsistent($shop, $tracked, $to, "move {$move} ({$current->value} → {$to->value})");

        $current = $to;
    }

    expect(inShop($shop, fn () => $tracked['order']->events()->count()))->toBe(40);
});

it('does not take stock twice when the same move is sent twice', function () {
    [$owner, $shop] = ownerWithShop();
    $tracked = trackedOrder($shop);

    moveTracked($owner, $tracked['order'], OrderStatus::Confirmed);
    moveTracked($owner, $tracked['order'], OrderStatus::Confirmed);

    assertConsistent($shop, $tracked, OrderStatus::Confirmed, 'confirming twice');
    expect(inShop($shop, fn () => $tracked['order']->events()->count()))->toBe(1);
});

it('keeps two orders of the same size apart', function () {
    [$owner, $shop] = ownerWithShop();
    $first = trackedOrder($shop);
    $second = inShop($shop, function () use ($shop, $first): Order {
        $order = Order::factory()->create(['shop_id' => $shop->id, 'customer_id' => $first['customer']->id]);
        OrderItem::factory()->create(['order_id' => $order->id, 'shop_id' => $shop->id, 'variant_id' => $first['variant']->id, 'qty' => 3]);

        return $order;
    });

    moveTracked($owner, $first['order'], OrderStatus::Confirmed);
    moveTracked($owner, $second, OrderStatus::Packed);
    expect(inShop($shop, fn () => $first['variant']->fresh()->stock_qty))->toBe(START_STOCK - 2 - 3);

    moveTracked($owner, $first['order'], OrderStatus::Cancelled);
    expect(inShop($shop, fn () => $first['variant']->fresh()->stock_qty))->toBe(START_STOCK - 3);
});

it('updates the Money screen as orders are delivered, paid and undone', function () {
    [$owner, $shop] = ownerWithShop();
    $tracked = trackedOrder($shop);
    $order = $tracked['order'];
    $report = fn (): array => $this->actingAs($owner)->get('/money')->viewData('page')['props']['report'];

    moveTracked($owner, $order, OrderStatus::Sent);
    expect($report()['summary']['revenue'])->toBe(0)
        ->and($report()['cod']['inTransit'])->toBe(9600)
        ->and($report()['cod']['withCouriers'])->toBe(0);

    moveTracked($owner, $order, OrderStatus::Delivered);
    $delivered = $report();
    // Revenue is the items (delivery passes through to the courier); profit takes off what they cost.
    expect($delivered['summary']['revenue'])->toBe(9000)
        ->and($delivered['summary']['productCost'])->toBe(4000)
        ->and($delivered['summary']['delivered'])->toBe(1)
        ->and($delivered['cod']['inTransit'])->toBe(0)
        ->and($delivered['cod']['withCouriers'])->toBe(9600);

    $this->actingAs($owner)->patch("/orders/{$order->id}/payment", ['payment_status' => 'cod_received'])->assertSessionHasNoErrors();
    expect($report()['cod']['withCouriers'])->toBe(0)
        ->and($report()['cod']['receivedInPeriod'])->toBe(9600);

    // The buyer sent it back: no revenue, and the lost delivery fee counts against profit.
    moveTracked($owner, $order, OrderStatus::Returned);
    $returned = $report();
    expect($returned['summary']['revenue'])->toBe(0)
        ->and($returned['summary']['returns'])->toBe(600);
});

it('updates the order lists, the customer page and the order page as an order moves', function () {
    [$owner, $shop] = ownerWithShop();
    $tracked = trackedOrder($shop);
    $order = $tracked['order'];

    $this->actingAs($owner)->get('/orders')->assertInertia(fn (Assert $page) => $page
        ->where('counts.new', 1)
        ->where('list.data.0.status', 'new')
        ->where('list.data.0.next', 'confirmed'));

    moveTracked($owner, $order, OrderStatus::Confirmed);

    $this->actingAs($owner)->get('/orders')->assertInertia(fn (Assert $page) => $page
        ->missing('counts.new')
        ->where('counts.confirmed', 1)
        ->where('list.data.0.status', 'confirmed')
        ->where('list.data.0.next', 'packed'));

    moveTracked($owner, $order, OrderStatus::Sent);
    moveTracked($owner, $order, OrderStatus::Delivered);

    // Delivered, but the courier still holds the cash: it stays in the list until the money arrives.
    $this->actingAs($owner)->get('/orders')->assertInertia(fn (Assert $page) => $page
        ->where('counts.active', 1)
        ->where('counts.delivered', 1)
        ->where('list.data.0.status', 'delivered'));

    $this->actingAs($owner)->get("/customers/{$tracked['customer']->id}")->assertInertia(fn (Assert $page) => $page
        ->where('customer.totalSpent', 9600)
        ->where('orders.0.status', 'delivered'));

    $this->actingAs($owner)->get("/orders/{$order->id}")->assertInertia(fn (Assert $page) => $page
        ->where('order.status', 'delivered')
        ->where('order.paymentStatus', 'cod_collected_by_courier')
        ->where('order.timeline.0.status', 'delivered')
        ->where('order.messages.ka.2.key', 'thanks')
        ->where('order.messages.ka.2.suggested', true));

    // Once the cash is in the shop's hands the order is finished and moves to history.
    $this->actingAs($owner)->patch("/orders/{$order->id}/payment", ['payment_status' => 'cod_received'])->assertSessionHasNoErrors();

    $this->actingAs($owner)->get('/orders')->assertInertia(fn (Assert $page) => $page
        ->where('counts.active', 0)
        ->where('counts.delivered', 0)
        ->where('counts.history', 1)
        ->has('list.data', 0));
});

it('tells the team when confirming an order leaves a size running low or sold out', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $tracked = trackedOrder($shop);
    inShop($shop, fn () => $tracked['variant']->update(['stock_qty' => ORDERED_QTY]));
    Notification::fake();

    moveTracked($staff, $tracked['order'], OrderStatus::Confirmed);

    Notification::assertSentTo([$owner, $staff], StockAlertNotification::class, fn (StockAlertNotification $alert): bool => $alert->level === StockAlertNotification::OUT);
    expect(inShop($shop, fn () => $tracked['variant']->fresh()->stock_qty))->toBe(0);
});
