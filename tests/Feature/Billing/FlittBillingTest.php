<?php

use App\Enums\Billing\ChargeKind;
use App\Enums\Billing\ChargeStatus;
use App\Enums\Billing\SubscriptionStatus;
use App\Enums\Plan;
use App\Models\Payment;
use App\Models\Subscription;
use App\Services\Billing\FlittClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Paying for plans and AI replies through Flitt: checkout, callbacks (signed), renewals from the saved card.
*/

beforeEach(function () {
    config([
        'services.flitt.merchant_id' => '1549901',
        'services.flitt.secret_key' => 'test',
        'services.flitt.callback_ips' => [],
        'app.url' => 'https://example.test',
    ]);
});

/**
 * Fields as Flitt sends them, signed with the test key.
 *
 * @param  array<string, mixed>  $fields
 * @return array<string, mixed>
 */
function flittSigned(array $fields): array
{
    return [...$fields, 'signature' => app(FlittClient::class)->sign($fields)];
}

function approvedFields(Payment $payment, array $extra = []): array
{
    return flittSigned([
        'order_id' => $payment->order_id,
        'merchant_id' => 1549901,
        'order_status' => 'approved',
        'response_status' => 'success',
        'amount' => (string) $payment->amount,
        'currency' => 'GEL',
        'payment_id' => 805230052,
        'masked_card' => '444455XXXXXX1111',
        'card_type' => 'VISA',
        'rectoken' => 'tok_123',
        ...$extra,
    ]);
}

it('signs requests the way Flitt documents it', function () {
    $signature = app(FlittClient::class)->sign([
        'server_callback_url' => 'http://myshop/callback/',
        'order_id' => 'TestOrder2',
        'currency' => 'GEL',
        'merchant_id' => 1549901,
        'order_desc' => 'Test payment',
        'amount' => 1000,
    ]);

    // The docs' string for this request: the secret first, then values in key order, empty ones left out.
    expect($signature)->toBe(sha1('test|1000|GEL|1549901|Test payment|TestOrder2|http://myshop/callback/'));
});

it('sends the owner to Flitt checkout for a plan, saving the card', function () {
    Http::fake(['pay.flitt.com/api/checkout/url' => Http::response(['response' => ['response_status' => 'success', 'checkout_url' => 'https://pay.flitt.com/merchants/abc/checkout', 'payment_id' => '1']])]);
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'business', 'period' => 'yearly'], ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'https://pay.flitt.com/merchants/abc/checkout');

    $payment = Payment::query()->sole();
    expect($payment->kind)->toBe(ChargeKind::Subscription)
        ->and($payment->amount)->toBe(Plan::Business->yearlyPrice())
        ->and($payment->status)->toBe(ChargeStatus::Pending)
        ->and($shop->refresh()->plan())->toBe(Plan::Start);

    Http::assertSent(function (Request $request) use ($payment): bool {
        $body = $request['request'];

        return $body['order_id'] === $payment->order_id
            && $body['amount'] === Plan::Business->yearlyPrice()
            && $body['required_rectoken'] === 'Y'
            && $body['server_callback_url'] === 'https://example.test/webhooks/flitt'
            && $body['signature'] === app(FlittClient::class)->sign($body);
    });
});

it('starts the plan when Flitt calls back with an approved payment', function () {
    [, $shop] = ownerWithShop();
    $payment = Payment::factory()->for($shop)->create(['plan' => Plan::Business, 'period' => 'monthly', 'amount' => Plan::Business->monthlyPrice()]);

    $this->postJson('/webhooks/flitt', approvedFields($payment))->assertOk();
    // Flitt retries: applying it twice changes nothing.
    $this->postJson('/webhooks/flitt', approvedFields($payment))->assertOk();

    $subscription = Subscription::query()->sole();
    expect($payment->refresh()->status)->toBe(ChargeStatus::Approved)
        ->and($subscription->plan)->toBe(Plan::Business)
        ->and($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and($shop->savedCard()->sole()->token)->toBe('tok_123')
        ->and($shop->savedCard()->sole()->label())->toBe('Visa •••• 1111')
        ->and($subscription->current_period_ends_at->isSameDay(now()->addMonthNoOverflow()))->toBeTrue()
        ->and($shop->refresh()->plan())->toBe(Plan::Business)
        ->and($shop->aiRepliesPerMonth())->toBe(12000);
});

it('rejects callbacks with a wrong signature or a different amount', function () {
    [, $shop] = ownerWithShop();
    $payment = Payment::factory()->for($shop)->create();

    $this->postJson('/webhooks/flitt', [...approvedFields($payment), 'signature' => str_repeat('0', 40)])->assertForbidden();
    expect($payment->refresh()->status)->toBe(ChargeStatus::Pending);

    $this->postJson('/webhooks/flitt', approvedFields($payment, ['amount' => '1']))->assertOk();
    expect($payment->refresh()->status)->toBe(ChargeStatus::Declined)
        ->and(Subscription::query()->count())->toBe(0);
});

it('applies the result when the owner comes back from checkout, then shows the plan page', function () {
    [$owner, $shop] = ownerWithShop();
    $payment = Payment::factory()->for($shop)->create(['kind' => ChargeKind::TopUp, 'plan' => null, 'period' => null, 'ai_replies' => 2000, 'amount' => 2500]);

    $this->post('/billing/flitt/return', approvedFields($payment))->assertRedirect('/settings/plan?payment='.$payment->order_id);

    expect($shop->refresh()->aiReplyCredits())->toBe(2000);

    $this->actingAs($owner)->get('/settings/plan?payment='.$payment->order_id)
        ->assertInertia(fn ($page) => $page->where('returnedPayment', ['status' => 'approved', 'kind' => 'top_up'])->where('billing.mode', 'flitt'));
});

it('credits unused days of the old plan when upgrading', function () {
    [, $shop] = ownerWithShop();
    Subscription::factory()->for($shop)->create(['plan' => Plan::Start, 'current_period_ends_at' => now()->addDays(15)]);
    $payment = Payment::factory()->for($shop)->create(['plan' => Plan::Pro, 'amount' => Plan::Pro->monthlyPrice()]);

    $this->postJson('/webhooks/flitt', approvedFields($payment))->assertOk();

    // Half a month of Starter (19900) is worth ~9950 tetri, ~6 days of Pro (49900/month).
    $endsAt = Subscription::query()->sole()->current_period_ends_at;
    expect($endsAt->greaterThan(now()->addMonthNoOverflow()->addDays(5)))->toBeTrue()
        ->and($endsAt->lessThan(now()->addMonthNoOverflow()->addDays(7)))->toBeTrue();
});

it('does not sell another plan while the paid one runs with AI replies left, and says when it can', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    $subscription = Subscription::factory()->for($shop)->create(['plan' => Plan::Business, 'current_period_ends_at' => now()->addDays(20)]);

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'pro', 'period' => 'monthly'])->assertRedirect()->assertInertiaFlash('error');

    Http::assertNothingSent();
    expect($subscription->refresh()->pending_plan)->toBeNull();

    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page
        ->where('plans.1.change.mode', 'locked')
        ->where('plans.1.change.opensOn', now()->addDays(13)->translatedFormat('j F Y')));
});

it('queues the next plan in the last days of the paid one: it starts when that ends, with fresh AI replies', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    $subscription = Subscription::factory()->for($shop)->create(['plan' => Plan::Business, 'current_period_ends_at' => now()->addDays(5)]);

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'pro', 'period' => 'monthly'])->assertRedirect();

    // Nothing is charged now: Business keeps working with its replies until it ends.
    Http::assertNothingSent();
    expect($subscription->refresh()->pending_plan)->toBe(Plan::Pro)
        ->and($subscription->plan)->toBe(Plan::Business)
        ->and($shop->fresh()->plan())->not->toBe(Plan::Pro);

    // Pro is paid for in the last 3 days, but Business keeps going until its own end date.
    $endsAt = $subscription->current_period_ends_at->copy();
    $this->travelTo($endsAt->copy()->subDays(2));
    $payment = Payment::factory()->for($shop)->create(['kind' => ChargeKind::Renewal, 'plan' => Plan::Pro, 'amount' => Plan::Pro->monthlyPrice()]);
    $this->postJson('/webhooks/flitt', approvedFields($payment))->assertOk();

    expect($subscription->refresh()->plan)->toBe(Plan::Business)
        ->and($subscription->switch_at->equalTo($endsAt))->toBeTrue()
        ->and($subscription->current_period_ends_at->equalTo($endsAt->copy()->addMonthNoOverflow()))->toBeTrue()
        ->and($shop->fresh()->plan())->not->toBe(Plan::Pro);

    // Its day comes: Pro starts, and its AI replies count from then.
    $this->travelTo($endsAt->copy()->addMinutes(5));
    $this->artisan('billing:renew');

    expect($subscription->refresh()->plan)->toBe(Plan::Pro)
        ->and($subscription->switch_at)->toBeNull()
        ->and($subscription->pending_plan)->toBeNull()
        ->and($shop->fresh()->plan())->toBe(Plan::Pro)
        ->and($shop->fresh()->settings['ai_usage_from'] ?? null)->not->toBeNull();
    Http::assertNothingSent();
});

it('starts a new plan right away with fresh AI replies once the month’s replies are used up', function () {
    config(['businessos.plans.business.ai_replies' => 0]);
    Http::fake(['pay.flitt.com/api/checkout/url' => Http::response(['response' => ['response_status' => 'success', 'checkout_url' => 'https://pay.flitt.com/merchants/abc/checkout', 'payment_id' => '1']])]);
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['plan' => 'business']]);
    Subscription::factory()->for($shop)->create(['plan' => Plan::Business, 'current_period_ends_at' => now()->addDays(20)]);

    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page->where('plans.1.change.mode', 'now'));
    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'pro', 'period' => 'monthly'], ['X-Inertia' => 'true'])
        ->assertHeader('X-Inertia-Location', 'https://pay.flitt.com/merchants/abc/checkout');

    $payment = Payment::query()->latest('id')->first();
    expect($payment->plan)->toBe(Plan::Pro);

    // Approved: Pro starts today and its AI replies count from now.
    $this->postJson('/webhooks/flitt', approvedFields($payment))->assertOk();
    expect($shop->fresh()->plan())->toBe(Plan::Pro)
        ->and($shop->fresh()->settings['ai_usage_from'] ?? null)->not->toBeNull();
});

/**
 * Flitt answers every saved-card charge with this outcome.
 */
function fakeRenewals(string $orderStatus): void
{
    Http::fake(fn (Request $request) => Http::response(['response' => flittSigned([
        'order_id' => $request['request']['order_id'], 'order_status' => $orderStatus, 'response_status' => 'success',
        'amount' => (string) $request['request']['amount'], 'currency' => 'GEL', 'masked_card' => '444455XXXXXX1111',
        'response_description' => $orderStatus === 'declined' ? 'Insufficient funds' : '',
    ])]));
}

it('does not charge before the period enters its last 3 days', function () {
    fakeRenewals('approved');
    [, $shop] = ownerWithShop();
    Subscription::factory()->for($shop)->create(['current_period_ends_at' => now()->addHours(73)]);

    $this->artisan('billing:renew');

    Http::assertNothingSent();
});

it('renews from the saved card once the period enters its last 3 days, without losing those days', function () {
    fakeRenewals('approved');
    [, $shop] = ownerWithShop();
    $subscription = Subscription::factory()->for($shop)->create(['current_period_ends_at' => now()->addHours(71)]);
    $endedAt = $subscription->current_period_ends_at;
    $token = $shop->savedCard()->sole()->token;

    $this->artisan('billing:renew')->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/recurring') && $request['request']['rectoken'] === $token && $request['request']['amount'] === Plan::Start->monthlyPrice());
    $subscription->refresh();
    expect($subscription->plan)->toBe(Plan::Start)
        ->and($subscription->current_period_ends_at->isSameDay($endedAt->copy()->addMonthNoOverflow()))->toBeTrue()
        ->and(Payment::query()->sole()->kind)->toBe(ChargeKind::Renewal);
});

it('keeps the AI until the period ends after a declined renewal, then stops only the AI', function () {
    fakeRenewals('declined');
    [$owner, $shop] = ownerWithShop();
    // Extra replies bought earlier do not keep the AI going on an unpaid plan.
    $shop->update(['settings' => ['ai_replies' => true, 'ai_reply_credits' => 50]]);
    $subscription = Subscription::factory()->for($shop)->create(['current_period_ends_at' => now()->addHours(20)]);

    $this->artisan('billing:renew');
    expect($subscription->refresh()->status)->toBe(SubscriptionStatus::PastDue)
        ->and($subscription->next_attempt_at?->isFuture())->toBeTrue()
        ->and($shop->refresh()->aiRepliesEnabled())->toBeTrue();

    // Not retried again the same day.
    $this->artisan('billing:renew');
    expect(Payment::query()->count())->toBe(1);

    // The period ends unpaid: the AI stops, the rest of the app keeps working.
    $this->travel(21)->hours();
    expect($shop->refresh()->aiRepliesEnabled())->toBeFalse()
        ->and($shop->aiRepliesPerMonth())->toBe(0)
        ->and($shop->aiReplyCredits())->toBe(50);
    $this->actingAs($owner)->get('/orders')->assertOk();
    $this->actingAs($owner)->get('/inbox')->assertOk();
    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn ($page) => $page->where('subscription.aiActive', false));

    foreach ([1, 2, 3] as $day) {
        $this->travel(25)->hours();
        $this->artisan('billing:renew');
    }

    expect($subscription->refresh()->status)->toBe(SubscriptionStatus::Expired)
        ->and(Payment::query()->count())->toBe(4);
});

it('keeps the AI to the last paid day even when every renewal attempt has already failed', function () {
    [, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true]]);
    Subscription::factory()->for($shop)->create(['status' => SubscriptionStatus::Expired, 'current_period_ends_at' => now()->addHours(5)]);

    expect($shop->refresh()->aiRepliesEnabled())->toBeTrue();

    $this->travel(6)->hours();
    expect($shop->refresh()->aiRepliesEnabled())->toBeFalse();
});

it('turns the AI back on when a retry goes through', function () {
    [, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true]]);
    $subscription = Subscription::factory()->for($shop)->create(['status' => SubscriptionStatus::PastDue, 'current_period_ends_at' => now()->subHours(2), 'failed_attempts' => 1, 'next_attempt_at' => now()->subMinute()]);
    expect($shop->refresh()->aiRepliesEnabled())->toBeFalse();

    fakeRenewals('approved');
    $this->artisan('billing:renew');

    expect($subscription->refresh()->status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->current_period_ends_at->isFuture())->toBeTrue()
        ->and($shop->refresh()->aiRepliesEnabled())->toBeTrue();
});

it('lets the owner cancel renewal, keeping the plan until the paid period ends', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    $subscription = Subscription::factory()->for($shop)->create();

    $this->actingAs($owner)->delete('/settings/plan/subscription')->assertRedirect();
    expect($subscription->refresh()->cancel_at_period_end)->toBeTrue()
        ->and($shop->refresh()->aiRepliesPerMonth())->toBe(6000);

    // Not ended a day early just because renewals run a day early.
    $this->travelTo($subscription->current_period_ends_at->copy()->subHours(12));
    $this->artisan('billing:renew');
    expect($subscription->refresh()->status)->toBe(SubscriptionStatus::Active)
        ->and($shop->refresh()->aiRepliesPerMonth())->toBe(6000);

    $this->travel(13)->hours();
    $this->artisan('billing:renew');

    Http::assertNothingSent();
    expect($subscription->refresh()->status)->toBe(SubscriptionStatus::Expired);
});

it('keeps staff away from paying and cancelling', function () {
    [, $shop] = ownerWithShop();
    Subscription::factory()->for($shop)->create();
    $staff = staffOf($shop);

    $this->actingAs($staff)->post('/settings/plan/top-up')->assertForbidden();
    $this->actingAs($staff)->delete('/settings/plan/subscription')->assertForbidden();
});
