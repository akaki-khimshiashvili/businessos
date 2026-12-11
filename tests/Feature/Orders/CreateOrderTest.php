<?php

use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\CustomerStage;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * A product with one size in stock, in the given shop.
 */
function catalogVariant(Shop $shop, int $stock = 3, string $size = 'M', int $price = 4500): ProductVariant
{
    return inShop($shop, function () use ($shop, $stock, $size, $price): ProductVariant {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი კაბა', 'sell_price' => $price, 'cost_price' => 2000]);

        return ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'size' => $size, 'color' => null, 'stock_qty' => $stock]);
    });
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function orderPayload(array $overrides = []): array
{
    return array_replace([
        'customer_id' => null,
        'customer' => ['name' => 'ნინო ბერიძე', 'phone' => '555 12 34 56', 'instagram_handle' => ''],
        'channel' => 'instagram',
        'items' => [['variant_id' => null, 'name' => 'სათვალე', 'qty' => 1, 'unit_price' => '30']],
        'delivery_fee' => '6',
        'discount' => '',
        'payment_type' => 'cod',
        'paid' => false,
        'courier' => 'trackings',
        'city' => 'თბილისი',
        'delivery_address' => 'ვაჟა-ფშაველას 12',
        'note' => '',
        'confirm' => false,
    ], $overrides);
}

it('creates an order for a new buyer with totals in tetri and a timeline entry', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $variant = catalogVariant($shop, stock: 3);

    $this->actingAs($staff)->post('/orders', orderPayload([
        'items' => [
            ['variant_id' => $variant->id, 'qty' => 2, 'unit_price' => '45'],
            ['variant_id' => null, 'name' => 'სათვალე', 'qty' => 1, 'unit_price' => '12,50'],
        ],
        'discount' => '5',
    ]))->assertSessionHasNoErrors()->assertRedirect();

    $order = inShop($shop, fn () => Order::with(['items', 'customer', 'events'])->sole());

    expect($order)
        ->number->toBe(1)
        ->status->toBe(OrderStatus::New)
        ->subtotal->toBe(10250)
        ->discount->toBe(500)
        ->delivery_fee->toBe(600)
        ->total->toBe(10350)
        ->created_by->toBe($staff->id)
        ->and($order->customer)
        ->name->toBe('ნინო ბერიძე')
        ->phone->toBe('+995555123456')
        ->stage->toBe(CustomerStage::Customer)
        ->address->toBe('ვაჟა-ფშაველას 12')
        ->and($order->items->first())
        ->product_name->toBe('შავი კაბა')
        ->variant_label->toBe('M')
        ->unit_cost->toBe(2000)
        ->and($order->events->pluck('type')->all())->toBe(['created']);

    // A new order does not touch the shelf yet.
    expect(inShop($shop, fn () => $variant->fresh())->stock_qty)->toBe(3);
});

it('matches the buyer by phone, keeps their details and turns a potential customer into a customer', function () {
    [$owner, $shop] = ownerWithShop();
    $lead = inShop($shop, fn () => Customer::factory()->create([
        'shop_id' => $shop->id, 'name' => 'ნინო', 'phone' => '+995555123456', 'stage' => CustomerStage::Lead, 'address' => null, 'city' => 'ბათუმი',
    ]));

    $this->actingAs($owner)->post('/orders', orderPayload())->assertSessionHasNoErrors();

    inShop($shop, fn () => $lead->refresh());

    expect(inShop($shop, fn () => Customer::count()))->toBe(1)
        ->and($lead->stage)->toBe(CustomerStage::Customer)
        ->and($lead->name)->toBe('ნინო')
        ->and($lead->city)->toBe('ბათუმი')
        ->and($lead->address)->toBe('ვაჟა-ფშაველას 12')
        ->and(inShop($shop, fn () => Order::sole()->customer_id))->toBe($lead->id);
});

it('numbers orders one after another per shop', function () {
    [$owner, $shop] = ownerWithShop();
    [$otherOwner, $otherShop] = ownerWithShop();
    $shop->forceFill(['order_seq' => 41])->save();

    $this->actingAs($owner)->post('/orders', orderPayload());
    $this->actingAs($owner)->post('/orders', orderPayload());
    $this->actingAs($otherOwner)->post('/orders', orderPayload());

    expect(inShop($shop, fn () => Order::orderBy('number')->pluck('number')->all()))->toBe([42, 43])
        ->and(inShop($otherShop, fn () => Order::sole()->number))->toBe(1);
});

it('confirms straight away and takes the items from stock', function () {
    [$owner, $shop] = ownerWithShop();
    $variant = catalogVariant($shop, stock: 3);

    $this->actingAs($owner)->post('/orders', orderPayload([
        'items' => [['variant_id' => $variant->id, 'qty' => 2, 'unit_price' => '45']],
        'confirm' => true,
    ]))->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Order::sole()->status))->toBe(OrderStatus::Confirmed)
        ->and(inShop($shop, fn () => $variant->fresh())->stock_qty)->toBe(1);
});

it('saves the order as new when there is not enough stock to confirm it', function () {
    [$owner, $shop] = ownerWithShop();
    $variant = catalogVariant($shop, stock: 1);

    $response = $this->actingAs($owner)->post('/orders', orderPayload([
        'items' => [['variant_id' => $variant->id, 'qty' => 2, 'unit_price' => '45']],
        'confirm' => true,
    ]));

    $order = inShop($shop, fn () => Order::sole());

    $response->assertRedirect(route('orders.show', $order))->assertSessionHasErrors('stock');
    expect($order->status)->toBe(OrderStatus::New)
        ->and(inShop($shop, fn () => $variant->fresh())->stock_qty)->toBe(1);
});

it('rejects orders without items, unnamed items and items from another shop', function () {
    [$owner, $shop] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    $foreign = catalogVariant($otherShop);

    $this->actingAs($owner)->post('/orders', orderPayload(['items' => []]))->assertSessionHasErrors('items');
    $this->actingAs($owner)->post('/orders', orderPayload(['items' => [['variant_id' => null, 'name' => '', 'qty' => 1, 'unit_price' => '10']]]))->assertSessionHasErrors('items.0.name');
    $this->actingAs($owner)->post('/orders', orderPayload(['items' => [['variant_id' => $foreign->id, 'qty' => 1, 'unit_price' => '10']]]))->assertSessionHasErrors('items.0.variant_id');
    $this->actingAs($owner)->post('/orders', orderPayload(['customer' => ['name' => '', 'phone' => '']]))->assertSessionHasErrors('customer.name');

    expect(inShop($shop, fn () => Order::count()))->toBe(0);
});

it('fills the order form from a chat, matching the size to the exact variant', function () {
    [$owner, $shop] = ownerWithShop();
    $variant = catalogVariant($shop, size: 'M');
    $chat = inShop($shop, fn () => ChatConversation::factory()->intent(ChatIntent::Order)->create([
        'shop_id' => $shop->id,
        'buyer_name' => 'მარიამ ლომიძე',
        'extracted' => [
            'phone' => '+995599112233',
            'city' => 'ქუთაისი',
            'address' => 'რუსთაველის 5',
            'items' => [['productId' => $variant->product_id, 'name' => 'შავი კაბა', 'size' => 'm', 'color' => null, 'quantity' => 1]],
        ],
    ]));

    $this->actingAs($owner)->get("/orders/new?chat={$chat->id}")->assertInertia(fn (Assert $page) => $page
        ->component('Orders/Edit')
        ->where('fromChat.id', $chat->id)
        ->where('draft.customer.name', 'მარიამ ლომიძე')
        ->where('draft.customer.phone', '599 11 22 33')
        ->where('draft.city', 'ქუთაისი')
        ->where('draft.items.0.variantId', $variant->id)
        ->where('draft.items.0.unitPrice', '45')
        ->has('products', 1));
});

it('links an order to its chat, closes the chat and refuses a second order from it', function () {
    [$owner, $shop] = ownerWithShop();
    $chat = inShop($shop, fn () => ChatConversation::factory()->intent(ChatIntent::Order)->create(['shop_id' => $shop->id]));

    $this->actingAs($owner)->post('/orders', orderPayload(['chat_conversation_id' => $chat->id]))->assertSessionHasNoErrors();

    $order = inShop($shop, fn () => Order::sole());
    inShop($shop, fn () => $chat->refresh());

    expect($order->chat_conversation_id)->toBe($chat->id)
        ->and($chat->status)->toBe(ChatStatus::Done)
        ->and($chat->customer_id)->toBe($order->customer_id);

    $this->actingAs($owner)->get("/orders/new?chat={$chat->id}")->assertRedirect(route('orders.show', $order));
    $this->actingAs($owner)->post('/orders', orderPayload(['chat_conversation_id' => $chat->id]))->assertSessionHasErrors('chat');

    $this->actingAs($owner)->get("/inbox/{$chat->id}")->assertInertia(fn (Assert $page) => $page->where('conversation.order.number', $order->number));
});

it('goes from pasting a chat on the order form back to the form, filled in', function () {
    [$owner, $shop] = ownerWithShop();

    $response = $this->actingAs($owner)->post('/inbox', [
        'channel' => 'instagram',
        'transcript' => "ნინო: გამარჯობა, შავი კაბა M ზომა მინდა\nნინო: 555 12 34 56, ვაკე, ჭავჭავაძის 10",
        'then' => 'order',
    ]);

    $chat = inShop($shop, fn () => ChatConversation::sole());
    $response->assertRedirect(route('orders.create', ['chat' => $chat->id]));
});

it('changes a confirmed order and moves the stock with it', function () {
    [$owner, $shop] = ownerWithShop();
    $first = catalogVariant($shop, stock: 5, size: 'M');
    $second = inShop($shop, fn () => ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $first->product_id, 'size' => 'L', 'stock_qty' => 5]));

    $this->actingAs($owner)->post('/orders', orderPayload(['items' => [['variant_id' => $first->id, 'qty' => 2, 'unit_price' => '45']], 'confirm' => true]));
    $order = inShop($shop, fn () => Order::sole());

    $this->actingAs($owner)->put("/orders/{$order->id}", orderPayload(['items' => [['variant_id' => $second->id, 'qty' => 1, 'unit_price' => '45']]]))->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => $first->fresh())->stock_qty)->toBe(5)
        ->and(inShop($shop, fn () => $second->fresh())->stock_qty)->toBe(4)
        ->and(inShop($shop, fn () => Order::sole()->total))->toBe(5100)
        ->and(inShop($shop, fn () => Order::sole()->events()->pluck('type')->last()))->toBe('edited');
});

it('does not change an order that went to the courier', function () {
    [$owner, $shop] = ownerWithShop();
    $order = inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id, 'status' => OrderStatus::Sent]));

    $this->actingAs($owner)->get("/orders/{$order->id}/edit")->assertRedirect(route('orders.show', $order));
    $this->actingAs($owner)->put("/orders/{$order->id}", orderPayload())->assertSessionHasErrors('status');
});

it('marks a transfer as paid when the order is saved as paid', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/orders', orderPayload(['payment_type' => 'bank_transfer', 'paid' => true]));
    $this->actingAs($owner)->post('/orders', orderPayload(['payment_type' => 'cod', 'paid' => true]));

    expect(inShop($shop, fn () => Order::orderBy('number')->pluck('payment_status')->all()))->toBe([PaymentStatus::Paid, PaymentStatus::Unpaid]);
});

it('defaults a typed-in order to the channel of the shop\'s last order', function () {
    [$owner, $shop] = ownerWithShop();
    $otherShop = Shop::factory()->create();
    inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id, 'channel' => OrderChannel::Instagram]));
    inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id, 'channel' => OrderChannel::Phone]));
    inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id, 'channel' => OrderChannel::Shopify]));
    inShop($otherShop, fn () => Order::factory()->create(['shop_id' => $otherShop->id, 'channel' => OrderChannel::Viber]));

    $this->actingAs($owner)->get('/orders/new')->assertInertia(fn (Assert $page) => $page
        ->component('Orders/Edit')
        ->where('draft.channel', 'phone'));
});

it('defaults to instagram when the shop has no orders yet', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/orders/new')->assertInertia(fn (Assert $page) => $page->where('draft.channel', 'instagram'));
});

it('keeps the buyer\'s own channel when the order is for a known buyer', function () {
    [$owner, $shop] = ownerWithShop();
    $customer = inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id, 'source_channel' => OrderChannel::Facebook]));
    inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id, 'channel' => OrderChannel::Phone]));

    $this->actingAs($owner)->get("/orders/new?customer={$customer->id}")->assertInertia(fn (Assert $page) => $page
        ->where('draft.customer.id', $customer->id)
        ->where('draft.channel', 'facebook'));
});
