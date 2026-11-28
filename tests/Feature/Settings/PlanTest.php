<?php

use App\Enums\Plan;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The plans page: the catalog of plans, this month's AI chats, switching plans and adding chats. Online payment is not
| connected yet, so switching works only where billing.self_serve is on.
*/

beforeEach(function () {
    config(['businessos.billing.self_serve' => true]);
});

it('shows the owner the plans with prices, AI chats and the current plan', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page
        ->component('Settings/Plan')
        ->where('current.plan', 'start')
        ->where('current.period', 'monthly')
        ->has('plans', 5)
        ->where('plans.0', ['id' => 'lite', 'name' => 'Lite', 'pitch' => 'AI sorts, you answer.', 'monthly' => 2900, 'regular' => null, 'yearly' => 29000, 'aiChats' => 0, 'answersChats' => false, 'change' => ['mode' => 'now', 'opensOn' => null], 'popular' => false])
        ->where('plans.1', ['id' => 'basic', 'name' => 'Basic', 'pitch' => 'For a new shop.', 'monthly' => 3900, 'regular' => 4900, 'yearly' => 39000, 'aiChats' => 100, 'answersChats' => true, 'change' => ['mode' => 'now', 'opensOn' => null], 'popular' => false])
        ->where('plans.3.id', 'business')
        ->where('plans.3.monthly', 15900)
        ->where('plans.3.yearly', 159000)
        ->where('plans.3.aiChats', 900)
        ->where('plans.3.popular', true)
        ->where('current.answersChats', true)
        ->where('usage.used', 0)
        ->where('usage.allowance', 300)
        ->where('topUp', ['aiChats' => 100, 'price' => 2500])
        ->where('customFrom', 59000)
        ->where('sale', ['label' => 'Launch price', 'endsOn' => null])
        ->where('freeMonths', 2)
        ->where('selfServe', true));
});

it('keeps staff away from the plans', function () {
    [, $shop] = ownerWithShop();

    $this->actingAs(staffOf($shop))->get('/settings/plan')->assertForbidden();
    $this->actingAs(staffOf($shop))->put('/settings/plan', ['plan' => 'pro', 'period' => 'monthly'])->assertForbidden();
});

it('switches the plan, and the AI chats follow it', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'business', 'period' => 'yearly'])->assertSessionHasNoErrors();

    $shop->refresh();
    expect($shop->plan())->toBe(Plan::Business)
        ->and($shop->paysYearly())->toBeTrue()
        ->and($shop->aiChatsPerMonth())->toBe(900);
});

it('keeps the AI assistant on Basic, with its 100 AI chats', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true]]);

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'basic', 'period' => 'monthly'])->assertSessionHasNoErrors();

    expect($shop->fresh()->aiRepliesEnabled())->toBeTrue()
        ->and($shop->fresh()->aiChatsPerMonth())->toBe(100);
});

it('turns the AI assistant off for a shop with no AI chats', function () {
    [, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true, 'ai_chats_per_month' => 0]]);

    expect($shop->fresh()->aiRepliesEnabled())->toBeFalse();
});

it('adds extra AI chats that do not expire', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/settings/plan/top-up')->assertSessionHasNoErrors();
    $this->actingAs($owner)->post('/settings/plan/top-up')->assertSessionHasNoErrors();

    expect($shop->fresh()->aiChatCredits())->toBe(200)
        ->and($shop->fresh()->aiChatsPerMonth())->toBe(300);

    $this->travel(3)->months();

    expect($shop->fresh()->aiChatCredits())->toBe(200);

    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page->where('usage.credits', 200));
});

it('does not switch plans or add chats on a live server until online payment is connected', function () {
    config(['businessos.billing.self_serve' => false]);
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'pro', 'period' => 'monthly'])->assertForbidden();
    $this->actingAs($owner)->post('/settings/plan/top-up')->assertForbidden();

    expect($shop->fresh()->plan())->toBe(Plan::Start)
        ->and($shop->fresh()->aiChatsPerMonth())->toBe(300);
});

it('refuses a plan that does not exist', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'free-forever', 'period' => 'monthly'])->assertSessionHasErrors('plan');
});

it('stops showing the crossed-out prices once the sale has ended', function () {
    config(['businessos.billing.sale.ends_on' => now()->subDay()->toDateString()]);
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page
        ->where('sale', null)
        ->where('plans.3.regular', null)
        ->where('plans.3.monthly', 15900));
});

it('shows when the sale ends', function () {
    config(['businessos.billing.sale.ends_on' => '2026-12-31']);
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page
        ->where('sale.endsOn', '31 December')
        ->where('plans.3.regular', 19900));
});

it('keeps AI replies off on Lite, even with the switch on and extra chats left, and sells no extra chats there', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true, 'ai_chat_credits' => 50]]);

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'lite', 'period' => 'monthly'])->assertSessionHasNoErrors();

    $shop->refresh();
    expect($shop->plan())->toBe(Plan::Lite)
        ->and($shop->aiAnswersInPlan())->toBeFalse()
        ->and($shop->aiRepliesEnabled())->toBeFalse()
        ->and($shop->aiChatsPerMonth())->toBe(0);

    $this->actingAs($owner)->post('/settings/plan/top-up');
    expect($shop->fresh()->aiChatCredits())->toBe(50);

    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page->where('current.answersChats', false));
    $this->actingAs($owner)->get('/settings/channels')->assertInertia(fn (Assert $page) => $page->where('aiInPlan', false)->where('aiReplies', false));
});
