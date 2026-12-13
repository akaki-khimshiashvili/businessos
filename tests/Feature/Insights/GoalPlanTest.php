<?php

use App\Jobs\TailorGoalPlan;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

it('turns the owner’s goal into a plan from the shop’s own buyers, without AI', function () {
    Queue::fake();
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => ChatConversation::factory()->create(['shop_id' => $shop->id, 'last_buyer_message_at' => now()]));

    $this->actingAs($owner)->post(route('marketing.plan'), ['goal' => 'new_buyers', 'note' => '20 orders', 'budget' => 300])->assertRedirect();

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('ads.plan.goal', 'new_buyers')
            ->where('ads.plan.note', '20 orders')
            ->where('ads.plan.plays.0.key', 'follow_up')
            ->where('ads.plan.plays.1.key', 'small_ad')
            ->where('ads.plan.writing', false));

    Queue::assertNotPushed(TailorGoalPlan::class);
});

it('suggests discounting only what can still be ordered', function () {
    [$owner, $shop] = ownerWithShop();
    $this->actingAs($owner)->post(route('marketing.plan'), ['goal' => 'move_slow_sellers']);

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page->has('ads.plan.plays', 0));

    inShop($shop, function () use ($shop) {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'created_at' => now()->subDays(60)]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'stock_qty' => 2]);
    });

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page->where('ads.plan.plays.0.key', 'clearance'));
});

it('asks the AI to tailor the plan in the background when there is a key, and keeps staff out', function () {
    Queue::fake();
    config(['services.anthropic.api_key' => 'test-key']);
    [$owner, $shop] = ownerWithShop();

    $this->actingAs(staffOf($shop))->post(route('marketing.plan'), ['goal' => 'launch'])->assertForbidden();
    $this->actingAs($owner)->post(route('marketing.plan'), ['goal' => 'launch']);

    Queue::assertPushed(TailorGoalPlan::class, fn (TailorGoalPlan $job) => $job->shopId === $shop->id);
});
