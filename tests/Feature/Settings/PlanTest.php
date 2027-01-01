<?php

use App\Enums\Billing\SubscriptionStatus;
use App\Enums\Plan;
use App\Models\Subscription;
use App\Services\Assistant\AssistantAllowance;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The plans page: the catalog of plans, this month's AI replies, switching plans and adding replies. Online payment is not
| connected yet, so switching works only where billing.self_serve is on.
*/

beforeEach(function () {
    config(['businessos.billing.self_serve' => true]);
});

it('shows the owner the plans with prices, AI replies and the current plan', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page
        ->component('Settings/Plan')
        ->where('current.plan', 'start')
        ->where('current.period', 'monthly')
        ->has('plans', 3)
        ->where('plans.0', ['id' => 'start', 'name' => 'Starter', 'pitch' => 'For a shop that is just starting.', 'monthly' => 19900, 'regular' => 29000, 'yearly' => 199000, 'aiReplies' => 6000, 'teamSeats' => 2, 'doctorSeats' => null, 'aiAdvice' => 1, 'productLimit' => 60, 'change' => ['mode' => 'now', 'opensOn' => null], 'byAgreement' => false, 'popular' => false])
        ->where('plans.1.id', 'business')
        ->where('plans.1.monthly', 29900)
        ->where('plans.1.yearly', 299000)
        ->where('plans.1.aiReplies', 12000)
        ->where('plans.1.teamSeats', 5)
        ->where('plans.1.aiAdvice', 4)
        ->where('plans.1.productLimit', 150)
        ->where('plans.1.popular', true)
        ->where('plans.2.id', 'pro')
        ->where('plans.2.monthly', 49900)
        ->where('plans.2.aiReplies', 20000)
        ->where('plans.2.teamSeats', null)
        ->where('plans.2.aiAdvice', 8)
        ->where('plans.2.productLimit', 350)
        ->where('usage.used', 0)
        ->where('usage.allowance', 6000)
        ->where('topUp', ['aiReplies' => 2000, 'price' => 2500])
        ->where('sale', ['endsOn' => null, 'label' => 'Launch price'])
        ->where('freeMonths', 2)
        ->where('selfServe', true));
});

it('keeps staff away from the plans', function () {
    [, $shop] = ownerWithShop();

    $this->actingAs(staffOf($shop))->get('/settings/plan')->assertForbidden();
    $this->actingAs(staffOf($shop))->put('/settings/plan', ['plan' => 'pro', 'period' => 'monthly'])->assertForbidden();
});

it('switches the plan, and the AI replies follow it', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'business', 'period' => 'yearly'])->assertSessionHasNoErrors();

    $shop->refresh();
    expect($shop->plan())->toBe(Plan::Business)
        ->and($shop->paysYearly())->toBeTrue()
        ->and($shop->aiRepliesPerMonth())->toBe(12000);
});

it('keeps the AI assistant on Pro, with its 20000 AI replies', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true]]);

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'pro', 'period' => 'monthly'])->assertSessionHasNoErrors();

    expect($shop->fresh()->aiRepliesEnabled())->toBeTrue()
        ->and($shop->fresh()->aiRepliesPerMonth())->toBe(20000);
});

it('stops the assistant and AI suggestions when the paid plan lapses, and turns them back on with a new plan', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true, 'ai_reply_credits' => 50]]);
    $subscription = Subscription::factory()->for($shop)->expired()->create();

    $shop->refresh();
    expect($shop->aiRepliesEnabled())->toBeFalse()
        ->and($shop->aiRepliesPerMonth())->toBe(0)
        ->and($shop->aiReplyCredits())->toBe(50)
        ->and(app(AssistantAllowance::class)->mayDraftReplies($shop))->toBeFalse();

    $subscription->update(['status' => SubscriptionStatus::Active, 'current_period_ends_at' => now()->addMonth()]);

    expect($shop->fresh()->aiRepliesEnabled())->toBeTrue()
        ->and($shop->fresh()->aiRepliesPerMonth())->toBe(6000);
});

it('refuses the removed Lite plan', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'lite', 'period' => 'monthly'])->assertSessionHasErrors('plan');
});

it('turns the AI assistant off for a shop with no AI replies', function () {
    [, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true, 'ai_replies_per_month' => 0]]);

    expect($shop->fresh()->aiRepliesEnabled())->toBeFalse();
});

it('adds extra AI replies that do not expire', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/settings/plan/top-up')->assertSessionHasNoErrors();
    $this->actingAs($owner)->post('/settings/plan/top-up')->assertSessionHasNoErrors();

    expect($shop->fresh()->aiReplyCredits())->toBe(4000)
        ->and($shop->fresh()->aiRepliesPerMonth())->toBe(6000);

    $this->travel(3)->months();

    expect($shop->fresh()->aiReplyCredits())->toBe(4000);

    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page->where('usage.credits', 4000));
});

it('does not switch plans or add replies on a live server until online payment is connected', function () {
    config(['businessos.billing.self_serve' => false]);
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'pro', 'period' => 'monthly'])->assertForbidden();
    $this->actingAs($owner)->post('/settings/plan/top-up')->assertForbidden();

    expect($shop->fresh()->plan())->toBe(Plan::Start)
        ->and($shop->fresh()->aiRepliesPerMonth())->toBe(6000);
});

it('refuses a plan that does not exist', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'free-forever', 'period' => 'monthly'])->assertSessionHasErrors('plan');
});

it('stops showing the crossed-out prices once the sale has ended', function () {
    config(['businessos.plans.business.regular' => 29900, 'businessos.billing.sale.ends_on' => now()->subDay()->toDateString()]);
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page
        ->where('sale', null)
        ->where('plans.1.regular', null)
        ->where('plans.1.monthly', 29900));
});

it('shows when the sale ends', function () {
    $this->travelTo('2026-12-20 12:00');
    config(['businessos.plans.business.regular' => 39900, 'businessos.billing.sale.ends_on' => '2026-12-31']);
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page
        ->where('sale', ['label' => 'Launch price', 'endsOn' => '31 December'])
        ->where('plans.1.regular', 39900));
});
