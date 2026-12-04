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
        ->has('plans', 3)
        ->where('plans.0', ['id' => 'start', 'name' => 'Starter', 'pitch' => 'For a shop that is just starting.', 'monthly' => 12900, 'regular' => null, 'yearly' => 129000, 'aiChats' => 400, 'teamSeats' => 2, 'aiAdvice' => 1, 'answersChats' => true, 'change' => ['mode' => 'now', 'opensOn' => null], 'popular' => false])
        ->where('plans.1.id', 'business')
        ->where('plans.1.monthly', 24900)
        ->where('plans.1.yearly', 249000)
        ->where('plans.1.aiChats', 1200)
        ->where('plans.1.teamSeats', 5)
        ->where('plans.1.aiAdvice', 4)
        ->where('plans.1.popular', true)
        ->where('plans.2.id', 'pro')
        ->where('plans.2.monthly', 49900)
        ->where('plans.2.aiChats', 2800)
        ->where('plans.2.teamSeats', null)
        ->where('plans.2.aiAdvice', 8)
        ->where('current.answersChats', true)
        ->where('usage.used', 0)
        ->where('usage.allowance', 400)
        ->where('topUp', ['aiChats' => 100, 'price' => 2500])
        ->where('customFrom', 59000)
        ->where('sale', null)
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
        ->and($shop->aiChatsPerMonth())->toBe(1200);
});

it('keeps the AI assistant on Pro, with its 2800 AI chats', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true]]);

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'pro', 'period' => 'monthly'])->assertSessionHasNoErrors();

    expect($shop->fresh()->aiRepliesEnabled())->toBeTrue()
        ->and($shop->fresh()->aiChatsPerMonth())->toBe(2800);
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
        ->and($shop->fresh()->aiChatsPerMonth())->toBe(400);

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
        ->and($shop->fresh()->aiChatsPerMonth())->toBe(400);
});

it('refuses a plan that does not exist', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'free-forever', 'period' => 'monthly'])->assertSessionHasErrors('plan');
});

it('stops showing the crossed-out prices once the sale has ended', function () {
    config(['businessos.plans.business.regular' => 24900, 'businessos.billing.sale.ends_on' => now()->subDay()->toDateString()]);
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page
        ->where('sale', null)
        ->where('plans.1.regular', null)
        ->where('plans.1.monthly', 24900));
});

it('shows when the sale ends', function () {
    config(['businessos.plans.business.regular' => 29900, 'businessos.billing.sale.ends_on' => '2026-12-31']);
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page
        ->where('sale', ['label' => 'Launch price', 'endsOn' => '31 December'])
        ->where('plans.1.regular', 29900));
});
