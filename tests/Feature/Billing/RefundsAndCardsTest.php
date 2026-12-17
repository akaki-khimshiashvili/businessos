<?php

use App\Enums\Billing\ChargeKind;
use App\Enums\Billing\ChargeStatus;
use App\Enums\Billing\SubscriptionStatus;
use App\Enums\Plan;
use App\Models\Payment;
use App\Models\SavedCard;
use App\Models\Subscription;
use App\Notifications\BillingNotification;
use App\Services\Billing\FlittClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Self-serve refunds in the first day after paying, the saved card (add, change, remove), and what happens when a plan
| ends or is bought again later.
*/

beforeEach(function () {
    config([
        'services.flitt.merchant_id' => '1549901',
        'services.flitt.secret_key' => 'test',
        'services.flitt.callback_ips' => [],
        'app.url' => 'https://example.test',
    ]);
    Notification::fake();
});

/**
 * @param  array<string, mixed>  $fields
 * @return array<string, mixed>
 */
function signedByFlitt(array $fields): array
{
    return [...$fields, 'signature' => app(FlittClient::class)->sign($fields)];
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function flittResult(Payment $payment, string $status = 'approved', array $extra = []): array
{
    return signedByFlitt([
        'order_id' => $payment->order_id,
        'merchant_id' => 1549901,
        'order_status' => $status,
        'response_status' => 'success',
        'amount' => (string) $payment->amount,
        'currency' => $payment->currency,
        'masked_card' => '444455XXXXXX6666',
        'card_type' => 'VISA',
        'rectoken' => 'tok_new',
        ...$extra,
    ]);
}

/**
 * Flitt answers a refund request with this reverse_status.
 */
function fakeReverse(string $reverseStatus): void
{
    Http::fake(['pay.flitt.com/api/reverse/order_id' => fn (Request $request) => Http::response(['response' => signedByFlitt([
        'order_id' => $request['request']['order_id'], 'reverse_status' => $reverseStatus, 'response_status' => 'success',
    ])])]);
}

it('refunds the whole last payment through Flitt within a day of paying', function () {
    fakeReverse('approved');
    [$owner, $shop] = ownerWithShop();
    $payment = Payment::factory()->for($shop)->create(['plan' => Plan::Business, 'amount' => Plan::Business->monthlyPrice()]);
    $this->postJson('/webhooks/flitt', flittResult($payment))->assertOk();

    $this->travel(23)->hours();
    $this->actingAs($owner)->post('/settings/plan/refund', ['payment' => $payment->id])->assertRedirect()->assertInertiaFlash('success');

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/reverse/order_id')
        && $request['request']['order_id'] === $payment->order_id
        && $request['request']['amount'] === Plan::Business->monthlyPrice()
        && $request['request']['currency'] === 'GEL'
        && $request['request']['reverse_id'] === $payment->order_id.'_refund');

    expect($payment->refresh()->status)->toBe(ChargeStatus::Reversed)
        ->and($payment->refunded_at)->not->toBeNull();
    Notification::assertSentTo($owner, BillingNotification::class, fn (BillingNotification $notification): bool => $notification->toArray($owner)['stage'] === 'refunded');
});

it('ends the plan when a first purchase is refunded, and never charges the card again', function () {
    fakeReverse('approved');
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true]]);
    $payment = Payment::factory()->for($shop)->create();
    $this->postJson('/webhooks/flitt', flittResult($payment))->assertOk();
    expect($shop->refresh()->aiRepliesEnabled())->toBeTrue();

    $this->actingAs($owner)->post('/settings/plan/refund', ['payment' => $payment->id]);

    $subscription = Subscription::query()->sole();
    expect($subscription->status)->toBe(SubscriptionStatus::Expired)
        ->and($subscription->cancel_at_period_end)->toBeTrue()
        ->and($shop->refresh()->aiRepliesEnabled())->toBeFalse();

    $this->travel(2)->months();
    $this->artisan('billing:renew');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/api/recurring'));
    // They were told about the refund; "your plan has ended" on top would be noise.
    Notification::assertNotSentTo($owner, BillingNotification::class, fn (BillingNotification $notification): bool => $notification->toArray($owner)['stage'] !== 'refunded');
});

it('gives the free trial back when the purchase that ended it is refunded', function () {
    fakeReverse('approved');
    [$owner, $shop] = ownerWithShop();
    $shop->startTrial();
    $trial = $shop->refresh()->trial();
    $payment = Payment::factory()->for($shop)->create();
    $this->postJson('/webhooks/flitt', flittResult($payment))->assertOk();
    expect($shop->refresh()->trial())->toBeNull();

    $this->actingAs($owner)->post('/settings/plan/refund', ['payment' => $payment->id]);

    expect($shop->refresh()->trial())->toEqual($trial)
        ->and($shop->isOnTrial())->toBeTrue()
        ->and(Subscription::query()->count())->toBe(0);
});

it('puts an upgrade back to the plan and the paid time the shop had before', function () {
    fakeReverse('approved');
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['plan' => 'start']]);
    $subscription = Subscription::factory()->for($shop)->create(['plan' => Plan::Start, 'current_period_ends_at' => now()->addDays(15)->startOfSecond()]);
    $endsAt = $subscription->current_period_ends_at->copy();
    $payment = Payment::factory()->for($shop)->create(['plan' => Plan::Pro, 'amount' => Plan::Pro->monthlyPrice()]);
    $this->postJson('/webhooks/flitt', flittResult($payment))->assertOk();
    expect($shop->refresh()->plan())->toBe(Plan::Pro);

    $this->actingAs($owner)->post('/settings/plan/refund', ['payment' => $payment->id]);

    $subscription->refresh();
    expect($subscription->plan)->toBe(Plan::Start)
        ->and($subscription->current_period_ends_at->equalTo($endsAt))->toBeTrue()
        ->and($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->cancel_at_period_end)->toBeTrue()
        ->and($shop->refresh()->plan())->toBe(Plan::Start);
});

it('takes back only the extra period when an automatic renewal is refunded', function () {
    fakeReverse('approved');
    [$owner, $shop] = ownerWithShop();
    $subscription = Subscription::factory()->for($shop)->create(['current_period_ends_at' => now()->addDays(2)->startOfSecond()]);
    $endsAt = $subscription->current_period_ends_at->copy();
    $payment = Payment::factory()->for($shop)->create(['kind' => ChargeKind::Renewal]);
    $this->postJson('/webhooks/flitt', flittResult($payment))->assertOk();
    expect($subscription->refresh()->current_period_ends_at->equalTo($endsAt->copy()->addMonthNoOverflow()))->toBeTrue();

    $this->actingAs($owner)->post('/settings/plan/refund', ['payment' => $payment->id]);

    expect($subscription->refresh()->current_period_ends_at->equalTo($endsAt))->toBeTrue()
        ->and($subscription->cancel_at_period_end)->toBeTrue();

    // Back inside the last 3 days, and still not charged again.
    $this->artisan('billing:renew');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/api/recurring'));
});

it('removes the extra AI replies when a top-up is refunded, never going below zero', function () {
    fakeReverse('approved');
    [$owner, $shop] = ownerWithShop();
    $payment = Payment::factory()->for($shop)->create(['kind' => ChargeKind::TopUp, 'plan' => null, 'period' => null, 'ai_replies' => 2000, 'amount' => 2500]);
    $this->postJson('/webhooks/flitt', flittResult($payment))->assertOk();
    // Some were used since.
    $shop->refresh()->update(['settings' => [...$shop->settings, 'ai_reply_credits' => 1200]]);

    $this->actingAs($owner)->post('/settings/plan/refund', ['payment' => $payment->id]);

    expect($shop->refresh()->aiReplyCredits())->toBe(0);
});

it('refuses a refund after a day, for an older payment, and for another shop’s payment', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    $older = Payment::factory()->for($shop)->approved()->create(['paid_at' => now()->subHours(3)]);
    $last = Payment::factory()->for($shop)->approved()->create(['paid_at' => now()->subHour()]);
    $foreign = Payment::factory()->for($otherShop)->approved()->create();

    $this->actingAs($owner)->post('/settings/plan/refund', ['payment' => $older->id])->assertInertiaFlash('error');
    $this->actingAs($owner)->post('/settings/plan/refund', ['payment' => $foreign->id])->assertInertiaFlash('error');

    $this->travel(24)->hours();
    $this->actingAs($owner)->post('/settings/plan/refund', ['payment' => $last->id])->assertInertiaFlash('error');

    Http::assertNothingSent();
    expect(Payment::query()->where('status', ChargeStatus::Approved)->count())->toBe(3);
});

it('keeps staff away from refunds and the card', function () {
    Http::fake();
    [, $shop] = ownerWithShop();
    Subscription::factory()->for($shop)->create();
    $payment = Payment::factory()->for($shop)->approved()->create();
    $staff = staffOf($shop);

    $this->actingAs($staff)->post('/settings/plan/refund', ['payment' => $payment->id])->assertForbidden();
    $this->actingAs($staff)->post('/settings/plan/card')->assertForbidden();
    $this->actingAs($staff)->delete('/settings/plan/card')->assertForbidden();

    Http::assertNothingSent();
    expect(SavedCard::query()->count())->toBe(1);
});

it('changes nothing when Flitt refuses or the bank declines the refund', function (Closure $fake) {
    $fake();
    [$owner, $shop] = ownerWithShop();
    $payment = Payment::factory()->for($shop)->create();
    $this->postJson('/webhooks/flitt', flittResult($payment))->assertOk();

    $this->actingAs($owner)->post('/settings/plan/refund', ['payment' => $payment->id])->assertInertiaFlash('error');

    expect($payment->refresh()->status)->toBe(ChargeStatus::Approved)
        ->and($payment->refund_requested_at)->toBeNull()
        ->and(Subscription::query()->sole()->status)->toBe(SubscriptionStatus::Active);
})->with([
    'Flitt refuses' => [fn () => Http::fake(['*' => Http::response(['response' => ['response_status' => 'failure', 'error_code' => 1069, 'error_message' => 'Reverse not allowed.']])])],
    'the bank declines' => [fn () => fakeReverse('declined')],
]);

it('holds a refund the bank is still working on, charges nothing meanwhile, and finishes it later', function () {
    $state = (object) ['reversed' => false];
    Http::fake(function (Request $request) use ($state) {
        $orderId = $request['request']['order_id'];

        return Http::response(['response' => signedByFlitt(str_ends_with($request->url(), '/api/status/order_id')
            ? ['order_id' => $orderId, 'order_status' => $state->reversed ? 'reversed' : 'approved', 'response_status' => 'success']
            : ['order_id' => $orderId, 'reverse_status' => 'processing', 'response_status' => 'success'])]);
    });
    [$owner, $shop] = ownerWithShop();
    Subscription::factory()->for($shop)->create(['current_period_ends_at' => now()->addDays(2)]);
    $payment = Payment::factory()->for($shop)->create(['kind' => ChargeKind::TopUp, 'plan' => null, 'period' => null, 'ai_replies' => 2000, 'amount' => 2500]);
    $this->postJson('/webhooks/flitt', flittResult($payment))->assertOk();

    $this->actingAs($owner)->post('/settings/plan/refund', ['payment' => $payment->id]);
    expect($payment->refresh()->refund_requested_at)->not->toBeNull()
        ->and($shop->refresh()->aiReplyCredits())->toBe(2000);
    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page->where('refund.processing', true));

    $this->artisan('billing:renew');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/api/recurring'));

    $state->reversed = true;
    $this->artisan('billing:renew');

    expect($payment->refresh()->status)->toBe(ChargeStatus::Reversed)
        ->and($shop->refresh()->aiReplyCredits())->toBe(0);
});

it('treats a lost answer as unknown instead of failed', function () {
    Http::fake(['*' => Http::failedConnection()]);
    [$owner, $shop] = ownerWithShop();
    $payment = Payment::factory()->for($shop)->approved()->create();

    $this->actingAs($owner)->post('/settings/plan/refund', ['payment' => $payment->id])->assertInertiaFlash('success');

    expect($payment->refresh()->refund_requested_at)->not->toBeNull()
        ->and($payment->status)->toBe(ChargeStatus::Approved);
});

it('applies a refund made in Flitt’s dashboard once, however often Flitt says so', function () {
    [, $shop] = ownerWithShop();
    $payment = Payment::factory()->for($shop)->create(['kind' => ChargeKind::TopUp, 'plan' => null, 'period' => null, 'ai_replies' => 2000, 'amount' => 2500]);
    $this->postJson('/webhooks/flitt', flittResult($payment))->assertOk();
    $shop->refresh()->update(['settings' => [...$shop->settings, 'ai_reply_credits' => 5000]]);

    $this->postJson('/webhooks/flitt', flittResult($payment, 'reversed'))->assertOk();
    $this->postJson('/webhooks/flitt', flittResult($payment, 'reversed'))->assertOk();
    $this->postJson('/webhooks/flitt', flittResult($payment))->assertOk();

    expect($payment->refresh()->status)->toBe(ChargeStatus::Reversed)
        ->and($shop->refresh()->aiReplyCredits())->toBe(3000);
});

it('shows the refund offer and marks refunded payments in the history', function () {
    [$owner, $shop] = ownerWithShop();
    $payment = Payment::factory()->for($shop)->approved()->create();
    Payment::factory()->for($shop)->create(['status' => ChargeStatus::Reversed, 'paid_at' => now()->subWeek(), 'refunded_at' => now()]);

    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page
        ->where('refund.paymentId', $payment->id)
        ->where('refund.processing', false)
        ->where('payments.0.refunded', false)
        ->where('payments.0.card', '•••• 1111')
        ->where('payments.1.refunded', true));

    $this->travel(25)->hours();
    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page->where('refund', null));
});

it('sends the owner to Flitt to add a card, with nothing bought', function () {
    Http::fake(['pay.flitt.com/api/checkout/url' => Http::response(['response' => ['response_status' => 'success', 'checkout_url' => 'https://pay.flitt.com/merchants/abc/checkout', 'payment_id' => '1']])]);
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post('/settings/plan/card', [], ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'https://pay.flitt.com/merchants/abc/checkout');

    Http::assertSent(fn (Request $request): bool => $request['request']['verification'] === 'Y' && $request['request']['required_rectoken'] === 'Y' && $request['request']['amount'] === 100);
    expect(Payment::query()->sole()->kind)->toBe(ChargeKind::Card);
});

it('saves the card from Flitt’s answer, whether it says approved or already released', function (string $status) {
    [$owner, $shop] = ownerWithShop();
    $payment = Payment::factory()->for($shop)->create(['kind' => ChargeKind::Card, 'plan' => null, 'period' => null, 'amount' => 100]);

    $this->postJson('/webhooks/flitt', flittResult($payment, $status))->assertOk();

    expect($shop->savedCard()->sole()->token)->toBe('tok_new')
        ->and($payment->refresh()->paid_at)->toBeNull()
        ->and(Subscription::query()->count())->toBe(0);

    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page
        ->where('card', ['brand' => 'Visa', 'lastFour' => '6666'])
        ->where('payments', [])
        ->where('refund', null));
})->with(['approved', 'reversed']);

it('saves nothing from a declined card', function () {
    [, $shop] = ownerWithShop();
    $payment = Payment::factory()->for($shop)->create(['kind' => ChargeKind::Card, 'plan' => null, 'period' => null, 'amount' => 100]);

    $this->postJson('/webhooks/flitt', flittResult($payment, 'declined', ['rectoken' => '']))->assertOk();

    expect(SavedCard::query()->count())->toBe(0)
        ->and($payment->refresh()->status)->toBe(ChargeStatus::Declined);
});

it('replaces the card on file when another is added', function () {
    [, $shop] = ownerWithShop();
    Subscription::factory()->for($shop)->create();
    $payment = Payment::factory()->for($shop)->create(['kind' => ChargeKind::Card, 'plan' => null, 'period' => null, 'amount' => 100]);

    $this->postJson('/webhooks/flitt', flittResult($payment))->assertOk();

    expect(SavedCard::query()->sole()->token)->toBe('tok_new');
});

it('removes the card, and an old callback does not bring it back', function () {
    [$owner, $shop] = ownerWithShop();
    $payment = Payment::factory()->for($shop)->create(['kind' => ChargeKind::Card, 'plan' => null, 'period' => null, 'amount' => 100]);
    $this->postJson('/webhooks/flitt', flittResult($payment))->assertOk();

    $this->actingAs($owner)->delete('/settings/plan/card')->assertRedirect();
    expect(SavedCard::query()->count())->toBe(0);

    $this->postJson('/webhooks/flitt', flittResult($payment, 'reversed'))->assertOk();
    expect(SavedCard::query()->count())->toBe(0);
});

it('asks for a card once when a renewal is due without one, and charges it as soon as one is added', function () {
    Http::fake(fn (Request $request) => Http::response(['response' => signedByFlitt([
        'order_id' => $request['request']['order_id'], 'order_status' => 'approved', 'response_status' => 'success',
        'amount' => (string) $request['request']['amount'], 'currency' => 'GEL',
    ])]));
    [$owner, $shop] = ownerWithShop();
    $subscription = Subscription::factory()->for($shop)->withoutCard()->create(['current_period_ends_at' => now()->addHours(70)]);

    $this->artisan('billing:renew');
    $this->travel(25)->hours();
    $this->artisan('billing:renew');

    Http::assertNothingSent();
    Notification::assertSentToTimes($owner, BillingNotification::class, 1);
    expect($subscription->refresh()->status)->toBe(SubscriptionStatus::PastDue)
        ->and($subscription->failed_attempts)->toBe(0);

    $payment = Payment::factory()->for($shop)->create(['kind' => ChargeKind::Card, 'plan' => null, 'period' => null, 'amount' => 100]);
    $this->postJson('/webhooks/flitt', flittResult($payment))->assertOk();
    $this->artisan('billing:renew');

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/recurring') && $request['request']['rectoken'] === 'tok_new');
    expect($subscription->refresh()->status)->toBe(SubscriptionStatus::Active);
});

it('does not charge a plan that already ended just because a card is added', function () {
    Http::fake();
    [, $shop] = ownerWithShop();
    $subscription = Subscription::factory()->for($shop)->withoutCard()->create(['status' => SubscriptionStatus::PastDue, 'current_period_ends_at' => now()->subDay()]);
    $payment = Payment::factory()->for($shop)->create(['kind' => ChargeKind::Card, 'plan' => null, 'period' => null, 'amount' => 100]);

    $this->postJson('/webhooks/flitt', flittResult($payment))->assertOk();
    $this->artisan('billing:renew');

    Http::assertNothingSent();
    expect($subscription->refresh()->status)->toBe(SubscriptionStatus::Expired);
});

it('tells the owner once when a cancelled plan has ended, and leaves everything but the AI working', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true]]);
    $subscription = Subscription::factory()->for($shop)->create(['current_period_ends_at' => now()->addDays(10)]);

    $this->actingAs($owner)->delete('/settings/plan/subscription')->assertRedirect();

    // Through the last 3 days, up to the last hour: still theirs, nothing charged, nothing announced.
    $this->travelTo($subscription->current_period_ends_at->copy()->subHour());
    $this->artisan('billing:renew');
    expect($shop->refresh()->aiRepliesEnabled())->toBeTrue();
    Notification::assertNothingSent();

    $this->travel(2)->hours();
    $this->artisan('billing:renew');
    $this->artisan('billing:renew');

    Http::assertNothingSent();
    Notification::assertSentToTimes($owner, BillingNotification::class, 1);
    Notification::assertSentTo($owner, BillingNotification::class, fn (BillingNotification $notification): bool => $notification->toArray($owner)['stage'] === 'ended');
    expect($shop->refresh()->aiRepliesEnabled())->toBeFalse();
    $this->actingAs($owner)->get('/orders')->assertOk();
    $this->actingAs($owner)->get('/inbox')->assertOk();
    $this->actingAs($owner)->get('/settings/plan')->assertOk();
});

it('starts a plan bought again later from the day it is bought', function () {
    [, $shop] = ownerWithShop();
    $subscription = Subscription::factory()->for($shop)->expired()->create(['started_at' => now()->subMonths(5), 'current_period_ends_at' => now()->subDays(40)]);
    $this->travelTo(now()->startOfSecond());
    $payment = Payment::factory()->for($shop)->create();

    $this->postJson('/webhooks/flitt', flittResult($payment))->assertOk();

    $subscription->refresh();
    expect($subscription->started_at->equalTo(now()))->toBeTrue()
        ->and($subscription->current_period_ends_at->equalTo(now()->addMonthNoOverflow()))->toBeTrue()
        ->and($subscription->cancel_at_period_end)->toBeFalse()
        ->and($subscription->status)->toBe(SubscriptionStatus::Active);
});

it('starts a renewal that only went through after the plan had ended from that day', function () {
    [, $shop] = ownerWithShop();
    $subscription = Subscription::factory()->for($shop)->create(['status' => SubscriptionStatus::PastDue, 'started_at' => now()->subMonth(), 'current_period_ends_at' => now()->subHours(6)]);
    $this->travelTo(now()->startOfSecond());
    $payment = Payment::factory()->for($shop)->create(['kind' => ChargeKind::Renewal]);

    $this->postJson('/webhooks/flitt', flittResult($payment))->assertOk();

    expect($subscription->refresh()->started_at->equalTo(now()))->toBeTrue()
        ->and($subscription->current_period_ends_at->equalTo(now()->addMonthNoOverflow()))->toBeTrue();
});
