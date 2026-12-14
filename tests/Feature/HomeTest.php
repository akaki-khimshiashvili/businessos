<?php

use App\Enums\OrderStatus;
use App\Models\ChatConversation;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shop;
use Inertia\Testing\AssertableInertia as Assert;

it('shows the owner what waits for them and how today is going', function () {
    $this->travelTo(now()->setTime(15, 0));
    [$owner, $shop] = ownerWithShop();

    inShop($shop, function () use ($shop) {
        Order::factory()->create(['shop_id' => $shop->id, 'status' => OrderStatus::New]);
        Order::factory()->create(['shop_id' => $shop->id, 'status' => OrderStatus::Sent, 'created_at' => now()->subDay()]);
        ChatConversation::factory()->create([
            'shop_id' => $shop->id,
            'messages' => [
                ['author' => 'Nino', 'fromShop' => false, 'text' => 'Hello', 'time' => null, 'at' => now()->subDays(2)->toIso8601String()],
                ['author' => 'Nino', 'fromShop' => false, 'text' => 'Still there?', 'time' => null, 'at' => now()->subHour()->toIso8601String()],
                ['author' => 'Shop', 'fromShop' => true, 'text' => 'Yes', 'time' => null, 'at' => now()->toIso8601String(), 'byAssistant' => true],
            ],
            'last_message_at' => now(),
        ]);
    });

    // Another shop's work never shows up here.
    $other = Shop::factory()->create();
    inShop($other, fn () => Order::factory()->create(['shop_id' => $other->id, 'status' => OrderStatus::New]));

    $this->actingAs($owner)->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Home/Index')
        ->where('overview.todo.newOrders', 1)
        ->where('overview.todo.withCourier', 1)
        ->where('overview.todo.chatsWaiting', 1)
        ->where('overview.today.orders', 1)
        ->where('overview.today.ordersYesterday', 1)
        ->where('overview.today.buyerMessages', 1)
        ->where('overview.today.aiReplies', 1)
        ->has('overview.week', 7)
        ->has('overview.orders', 2)
        ->has('overview.chats', 1));
});

it('lists stock that is running out', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id])->variants()->create(['shop_id' => $shop->id, 'size' => 'M', 'stock_qty' => 0]));

    $this->actingAs($owner)->get('/')->assertInertia(fn (Assert $page) => $page
        ->where('overview.stock.soldOut', 1)
        ->where('overview.stock.items.0.qty', 0));
});

it('keeps the Home screen, with its money, to the owner', function () {
    [, $shop] = ownerWithShop();

    $this->actingAs(staffOf($shop))->get('/')->assertRedirect(route('orders.index'));
});
