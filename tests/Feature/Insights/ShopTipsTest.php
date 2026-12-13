<?php

use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Carbon::setTestNow('2026-12-03 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('lists the buyers who asked this week and have not ordered', function () {
    [$owner, $shop] = ownerWithShop();

    $waiting = inShop($shop, function () use ($shop) {
        $asked = ['shop_id' => $shop->id, 'intent' => ChatIntent::Price, 'last_buyer_message_at' => now()->subDay()];
        $waiting = ChatConversation::factory()->create([...$asked, 'buyer_name' => 'ნინო ბერიძე', 'extracted' => ['items' => [['productId' => null, 'name' => 'Samba OG']]]]);
        ChatConversation::factory()->create([...$asked, 'status' => ChatStatus::Done]);
        ChatConversation::factory()->create([...$asked, 'intent' => ChatIntent::Return]);
        ChatConversation::factory()->create([...$asked, 'last_buyer_message_at' => now()->subDays(20)]);

        return $waiting;
    });

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('ads.tips.waiting.count', 1)
            ->where('ads.tips.waiting.people.0.chatId', $waiting->id)
            ->where('ads.tips.waiting.people.0.name', 'ნინო ბერიძე')
            ->where('ads.tips.waiting.people.0.product', 'Samba OG'));
});

it('tips a product that is in stock and has never sold', function () {
    [$owner, $shop] = ownerWithShop();

    $product = inShop($shop, function () use ($shop) {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'created_at' => now()->subDays(60)]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'stock_qty' => 4]);

        return $product;
    });

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('ads.tips.products', 1)
            ->where('ads.tips.products.0.type', 'unsold')
            ->where('ads.tips.products.0.id', $product->id));
});

it('starts a sale from a tip with the product picked, and ignores another shop’s product', function () {
    [$owner, $shop] = ownerWithShop();
    [, $other] = ownerWithShop();
    $product = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id]));
    $foreign = inShop($other, fn () => Product::factory()->create(['shop_id' => $other->id]));

    $this->actingAs($owner)->get(route('sales.create', ['product' => $product->id]))
        ->assertInertia(fn (Assert $page) => $page->where('promotion.product_ids', [$product->id])->where('promotion.all_products', false));

    $this->actingAs($owner)->get(route('sales.create', ['product' => $foreign->id]))
        ->assertInertia(fn (Assert $page) => $page->where('promotion.product_ids', []));
});

it('asks to show a product only while a buyer can still order it, counting questions from chats', function () {
    [$owner, $shop] = ownerWithShop();

    $product = inShop($shop, function () use ($shop) {
        $asked = Product::factory()->create(['shop_id' => $shop->id]);
        $soldOut = Product::factory()->create(['shop_id' => $shop->id]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $asked->id, 'stock_qty' => 3]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $soldOut->id, 'stock_qty' => 0]);

        foreach ([[$asked, 5], [$soldOut, 8]] as [$item, $chats]) {
            ChatConversation::factory()->count($chats)->create(['shop_id' => $shop->id, 'extracted' => ['items' => [['productId' => $item->id, 'name' => $item->name]]]]);
        }

        return $asked;
    });

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('ads.tips.products', 1)
            ->where('ads.tips.products.0.type', 'asked')
            ->where('ads.tips.products.0.id', $product->id)
            ->where('ads.tips.products.0.asked', 5));
});
