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

/**
 * A new order for 2 × a size that has `stock` left, for a fresh customer.
 *
 * @return array{0: Order, 1: ProductVariant, 2: Customer}
 */
function orderWithStock(Shop $shop, int $stock = 5, PaymentType $payment = PaymentType::Cod): array
{
    return inShop($shop, function () use ($shop, $stock, $payment): array {
        $product = Product::factory()->create(['shop_id' => $shop->id]);
        $variant = ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'stock_qty' => $stock]);
        $customer = Customer::factory()->create(['shop_id' => $shop->id, 'total_spent' => 0, 'refused_count' => 0]);
        $order = Order::factory()->create([
            'shop_id' => $shop->id, 'customer_id' => $customer->id, 'payment_type' => $payment, 'subtotal' => 9000, 'delivery_fee' => 600, 'total' => 9600,
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'shop_id' => $shop->id, 'variant_id' => $variant->id, 'qty' => 2, 'unit_price' => 4500]);

        return [$order, $variant, $customer];
    });
}

function moveOrder(Order $order, OrderStatus $status, ?string $tracking = null): void
{
    test()->patch("/orders/{$order->id}/status", ['status' => $status->value, 'tracking_number' => $tracking])->assertSessionHasNoErrors();
}

it('takes stock on confirm and puts it back on cancel', function () {
    [$owner, $shop] = ownerWithShop();
    [$order, $variant] = orderWithStock($shop, stock: 5);
    $this->actingAs($owner);

    moveOrder($order, OrderStatus::Confirmed);
    expect(inShop($shop, fn () => $variant->fresh())->stock_qty)->toBe(3);

    // Moving on does not take it twice.
    moveOrder($order, OrderStatus::Packed);
    expect(inShop($shop, fn () => $variant->fresh())->stock_qty)->toBe(3);

    moveOrder($order, OrderStatus::Cancelled);
    expect(inShop($shop, fn () => $variant->fresh())->stock_qty)->toBe(5)
        ->and(inShop($shop, fn () => $order->fresh())->status)->toBe(OrderStatus::Cancelled);
});

it('counts a delivery as spent, hands the cash to the courier, and undoes both', function () {
    [$owner, $shop] = ownerWithShop();
    [$order, , $customer] = orderWithStock($shop);
    $this->actingAs($owner);

    moveOrder($order, OrderStatus::Sent, 'TG12345678');
    moveOrder($order, OrderStatus::Delivered);

    inShop($shop, fn () => $order->refresh());
    expect($order->payment_status)->toBe(PaymentStatus::CodCollectedByCourier)
        ->and($order->delivered_at)->not->toBeNull()
        ->and($order->tracking_number)->toBe('TG12345678')
        ->and(inShop($shop, fn () => $customer->fresh())->total_spent)->toBe(9600);

    moveOrder($order, OrderStatus::Sent);

    inShop($shop, fn () => $order->refresh());
    expect($order->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($order->delivered_at)->toBeNull()
        ->and(inShop($shop, fn () => $customer->fresh())->total_spent)->toBe(0);
});

it('counts a return as a refused delivery and puts the items back', function () {
    [$owner, $shop] = ownerWithShop();
    [$order, $variant, $customer] = orderWithStock($shop, stock: 5);
    $this->actingAs($owner);

    moveOrder($order, OrderStatus::Sent);
    expect(inShop($shop, fn () => $variant->fresh())->stock_qty)->toBe(3);

    moveOrder($order, OrderStatus::Returned);
    expect(inShop($shop, fn () => $variant->fresh())->stock_qty)->toBe(5)
        ->and(inShop($shop, fn () => $customer->fresh())->refused_count)->toBe(1);
});

it('refuses moves that make no sense, like returning an order the courier never had', function () {
    [$owner, $shop] = ownerWithShop();
    [$order] = orderWithStock($shop);

    $this->actingAs($owner)->patch("/orders/{$order->id}/status", ['status' => 'returned'])->assertSessionHasErrors('status');

    expect(inShop($shop, fn () => $order->fresh())->status)->toBe(OrderStatus::New);
});

it('does not confirm when a size has run out, and changes nothing', function () {
    [$owner, $shop] = ownerWithShop();
    [$order, $variant] = orderWithStock($shop, stock: 1);

    $this->actingAs($owner)->patch("/orders/{$order->id}/status", ['status' => 'confirmed'])->assertSessionHasErrors('stock');

    expect(inShop($shop, fn () => $order->fresh())->status)->toBe(OrderStatus::New)
        ->and(inShop($shop, fn () => $variant->fresh())->stock_qty)->toBe(1)
        ->and(inShop($shop, fn () => $order->events()->count()))->toBe(0);
});

it('writes every change to the timeline with who made it', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    [$order] = orderWithStock($shop);
    $this->actingAs($staff);

    moveOrder($order, OrderStatus::Confirmed);
    $this->patch("/orders/{$order->id}/tracking", ['tracking_number' => 'TG1'])->assertSessionHasNoErrors();

    $events = inShop($shop, fn () => $order->events()->get());
    expect($events->pluck('type')->all())->toBe(['status_changed', 'tracking_changed'])
        ->and($events->first()->payload)->toEqual(['from' => 'new', 'to' => 'confirmed'])
        ->and($events->pluck('actor_id')->unique()->all())->toBe([$staff->id]);
});

it('marks payments only with statuses that fit how the order is paid', function () {
    [$owner, $shop] = ownerWithShop();
    [$transfer] = orderWithStock($shop, payment: PaymentType::BankTransfer);
    [$cod] = orderWithStock($shop, payment: PaymentType::Cod);
    $this->actingAs($owner);

    $this->patch("/orders/{$transfer->id}/payment", ['payment_status' => 'paid'])->assertSessionHasNoErrors();
    $this->patch("/orders/{$cod->id}/payment", ['payment_status' => 'paid'])->assertSessionHasErrors('payment_status');
    $this->patch("/orders/{$cod->id}/payment", ['payment_status' => 'cod_received'])->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => $transfer->fresh())->payment_status)->toBe(PaymentStatus::Paid)
        ->and(inShop($shop, fn () => $cod->fresh())->payment_status)->toBe(PaymentStatus::CodReceived)
        ->and(inShop($shop, fn () => $transfer->events()->sole())->payload)->toEqual(['from' => 'unpaid', 'to' => 'paid']);
});

it('lets only the owner delete, and only orders that have not taken stock', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    [$fresh] = orderWithStock($shop);
    [$confirmed] = orderWithStock($shop);
    $this->actingAs($owner);
    moveOrder($confirmed, OrderStatus::Confirmed);

    $this->actingAs($staff)->delete("/orders/{$fresh->id}")->assertForbidden();
    $this->actingAs($owner)->delete("/orders/{$confirmed->id}")->assertForbidden();
    $this->actingAs($owner)->delete("/orders/{$fresh->id}")->assertRedirect(route('orders.index'));

    expect(inShop($shop, fn () => Order::pluck('id')->all()))->toBe([$confirmed->id]);
});

it('keeps other shops’ orders out of reach', function () {
    [$owner] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    [$order, $variant] = orderWithStock($otherShop);

    $this->actingAs($owner)->get("/orders/{$order->id}")->assertNotFound();
    $this->actingAs($owner)->patch("/orders/{$order->id}/status", ['status' => 'confirmed'])->assertNotFound();
    $this->actingAs($owner)->patch("/orders/{$order->id}/payment", ['payment_status' => 'cod_received'])->assertNotFound();
    $this->actingAs($owner)->put("/orders/{$order->id}", [])->assertNotFound();
    $this->actingAs($owner)->delete("/orders/{$order->id}")->assertNotFound();

    expect(inShop($otherShop, fn () => $variant->fresh())->stock_qty)->toBe(5);
});

it('jumps to any step of the progress bar, keeping stock right', function () {
    [$owner, $shop] = ownerWithShop();
    [$order, $variant] = orderWithStock($shop, stock: 5);
    $this->actingAs($owner);

    moveOrder($order, OrderStatus::Sent);
    expect(inShop($shop, fn () => $variant->fresh())->stock_qty)->toBe(3);

    // Back to "confirmed": the items are still off the shelf.
    moveOrder($order, OrderStatus::Confirmed);
    expect(inShop($shop, fn () => $variant->fresh())->stock_qty)->toBe(3);

    // Back to "new": nothing is taken yet, so the stock returns.
    moveOrder($order, OrderStatus::New);
    expect(inShop($shop, fn () => $variant->fresh())->stock_qty)->toBe(5)
        ->and(inShop($shop, fn () => $order->fresh())->status)->toBe(OrderStatus::New);
});
