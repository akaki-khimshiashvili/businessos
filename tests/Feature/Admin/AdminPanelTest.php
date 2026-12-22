<?php

use App\Enums\Billing\SubscriptionStatus;
use App\Enums\Currency;
use App\Enums\Plan;
use App\Models\Payment;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The admin panel: only BusinessOS operators, all shops with their plans and payments, and support actions.
*/

it('sends everyone without a console sign-in to the console sign-in page', function () {
    $this->get('/admin')->assertRedirect('/admin/login');

    [$owner] = ownerWithShop();
    $this->actingAs($owner)->get('/admin/shops')->assertRedirect('/admin/login');

    // Being an admin signed in to a shop is not enough: the console has its own sign-in.
    $this->actingAs(adminUser())->get('/admin')->assertRedirect('/admin/login');
});

it('grants admin access from the command line', function () {
    $user = User::factory()->create();

    $this->artisan('admin:grant', ['email' => $user->email])->assertSuccessful();
    expect($user->refresh()->is_admin)->toBeTrue();

    $this->artisan('admin:grant', ['email' => $user->email, '--revoke' => true])->assertSuccessful();
    expect($user->refresh()->is_admin)->toBeFalse();
});

it('shows the business at a glance', function () {
    $admin = adminUser();
    [, $shop] = ownerWithShop();
    Subscription::factory()->for($shop)->create(['plan' => Plan::Business, 'period' => 'yearly']);
    Payment::factory()->for($shop)->approved()->create(['amount' => 159000]);

    asAdmin($admin)->get('/admin')->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Overview')
        ->where('stats.shops', 1)
        ->where('stats.paying', 1)
        ->where('stats.mrr', ['GEL' => intdiv(Plan::Business->yearlyPrice(Currency::Gel), 12)])
        ->where('stats.revenue30d', ['GEL' => 159000])
        ->has('daily', 30)
        ->has('health.overall'));
});

it('lists shops with their owners and plans, and filters them', function () {
    $admin = adminUser();
    [$owner, $paying] = ownerWithShop();
    $paying->update(['name' => 'Paying shop']);
    ownerWithShop();
    Subscription::factory()->for($paying)->create(['status' => SubscriptionStatus::PastDue]);

    asAdmin($admin)->get('/admin/shops')->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Shops')
        ->has('shops.data', 2)
        ->where('counts.past_due', 1));

    asAdmin($admin)->get('/admin/shops?status=past_due')->assertInertia(fn (Assert $page) => $page
        ->has('shops.data', 1)
        ->where('shops.data.0.name', 'Paying shop')
        ->where('shops.data.0.owner.email', $owner->email)
        ->where('shops.data.0.status', 'past_due'));

    asAdmin($admin)->get('/admin/shops?q='.urlencode($owner->email))->assertInertia(fn (Assert $page) => $page->has('shops.data', 1));
});

it('shows one shop and lets the admin give free days and AI replies', function () {
    $admin = adminUser();
    [, $shop] = ownerWithShop();

    asAdmin($admin)->get("/admin/shops/{$shop->id}")->assertInertia(fn (Assert $page) => $page
        ->component('Admin/ShopShow')
        ->where('shop.status', 'none')
        ->has('members', 1));

    asAdmin($admin)->post("/admin/shops/{$shop->id}/extend", ['days' => 14])->assertRedirect();
    asAdmin($admin)->post("/admin/shops/{$shop->id}/credits", ['replies' => 50])->assertRedirect();

    $subscription = $shop->refresh()->subscription;
    expect($subscription?->status)->toBe(SubscriptionStatus::Active)
        ->and($subscription?->current_period_ends_at->isSameDay(now()->addDays(14)))->toBeTrue()
        ->and($shop->aiReplyCredits())->toBe(50);
});

it('switches a clinic onto the agreed plan and ends its trial', function () {
    $admin = adminUser();
    $clinic = Shop::factory()->clinic()->create();
    $clinic->startTrial();

    asAdmin($admin)->get("/admin/shops/{$clinic->id}")->assertInertia(fn (Assert $page) => $page->has('agreedPlans', 4));

    asAdmin($admin)->post("/admin/shops/{$clinic->id}/extend", ['days' => 30, 'plan' => 'pro'])->assertSessionHasErrors('plan');
    asAdmin($admin)->post("/admin/shops/{$clinic->id}/extend", ['days' => 30, 'plan' => 'clinic_solo'])->assertSessionHasNoErrors();

    $clinic->refresh();

    expect($clinic->plan())->toBe(Plan::ClinicSolo)
        ->and($clinic->trial())->toBeNull()
        ->and($clinic->subscription?->plan)->toBe(Plan::ClinicSolo)
        ->and($clinic->subscription?->current_period_ends_at->isSameDay(now()->addDays(30)))->toBeTrue();
});

it('lists payments', function () {
    $admin = adminUser();
    [, $shop] = ownerWithShop();
    Payment::factory()->for($shop)->approved()->create();
    Payment::factory()->for($shop)->create(['status' => 'declined']);

    asAdmin($admin)->get('/admin/payments?status=declined')->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Payments')
        ->has('payments.data', 1)
        ->where('totals.approvedCount', 1));
});
