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
use App\Services\Billing\SubscriptionBilling;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/*
| Payments that do not go in the happy order: lost answers, late and repeated callbacks, charges the bank takes its
| time over, and owners who cancel or come back in the middle of them.
*/

beforeEach(function () {
    config([
        'services.flitt.merchant_id' => '1549901',
        'services.flitt.secret_key' => 'test',
        'services.flitt.callback_ips' => [],
        'app.url' => 'https://example.test',
    ]);
    Notification::fake();
    Http::preventStrayRequests();
    $this->travelTo('2026-12-17 12:00:00');

    [$this->owner, $this->shop] = ownerWithShop();
    $this->flitt = new class
    {
        /** How /api/recurring answers: an order_status, "timeout", or "refused". */
        public string $recurring = 'approved';

        /** What /api/status/order_id says about any order: an order_status, or "not_found". */
        public string $status = 'processing';

        /** @var list<string> Order ids the saved card was charged under. */
        public array $charges = [];
    };

    $flitt = $this->flitt;

    Http::fake(function (Request $request) use ($flitt) {
        $sent = $request->data()['request'];

        if (str_ends_with($request->url(), '/api/checkout/url')) {
            return Http::response(['response' => ['response_status' => 'success', 'checkout_url' => 'https://pay.flitt.test/x', 'payment_id' => 1]]);
        }

        if (str_ends_with($request->url(), '/api/recurring')) {
            $flitt->charges[] = $sent['order_id'];

            return match ($flitt->recurring) {
                'timeout' => throw new ConnectionException('cURL error 28: Operation timed out'),
                'refused' => Http::response(['response' => ['response_status' => 'failure', 'error_code' => 1011, 'error_message' => 'Parameter is invalid']]),
                default => Http::response(['response' => answerFor(Payment::where('order_id', $sent['order_id'])->sole(), $flitt->recurring)]),
            };
        }

        if (str_ends_with($request->url(), '/api/status/order_id')) {
            return $flitt->status === 'not_found'
                ? Http::response(['response' => ['response_status' => 'failure', 'error_code' => 1018, 'error_message' => 'Order not found']])
                : Http::response(['response' => answerFor(Payment::where('order_id', $sent['order_id'])->sole(), $flitt->status)]);
        }

        return Http::response(status: 500);
    });
});

/**
 * Flitt's signed answer about a payment.
 *
 * @return array<string, mixed>
 */
function answerFor(Payment $payment, string $status): array
{
    $fields = [
        'order_id' => $payment->order_id,
        'merchant_id' => 1549901,
        'order_status' => $status,
        'response_status' => 'success',
        'amount' => (string) $payment->amount,
        'currency' => $payment->currency,
        'masked_card' => '444455XXXXXX6666',
        'card_type' => 'VISA',
        'rectoken' => 'tok_new',
    ];

    return [...$fields, 'signature' => app(FlittClient::class)->sign($fields)];
}

function dueSubscription(object $test, array $attributes = []): Subscription
{
    SavedCard::factory()->create(['shop_id' => $test->shop->id]);

    return Subscription::factory()->create([
        'shop_id' => $test->shop->id,
        'plan' => Plan::Business,
        'period' => 'monthly',
        'status' => SubscriptionStatus::Active,
        'current_period_ends_at' => now()->addDays(2),
        ...$attributes,
    ]);
}

function flittSays(object $test, Payment $payment, string $status): void
{
    $test->postJson(route('webhooks.flitt'), answerFor($payment, $status))->assertOk();
}

function runRenewals(object $test): void
{
    $test->artisan('billing:renew')->assertSuccessful();
}

describe('a renewal whose answer was lost', function () {
    it('is not counted as declined', function () {
        $subscription = dueSubscription($this);
        $this->flitt->recurring = 'timeout';

        runRenewals($this);

        expect(Payment::sole()->status->isFinal())->toBeFalse()
            ->and($subscription->fresh()->failed_attempts)->toBe(0);
        Notification::assertNothingSent();
    });

    it('does not charge the card a second time while nobody knows what happened', function () {
        dueSubscription($this);
        $this->flitt->recurring = 'timeout';
        runRenewals($this);

        $this->flitt->recurring = 'approved';
        $this->travel(25)->hours();
        runRenewals($this);

        expect($this->flitt->charges)->toHaveCount(1);
    });

    it('is applied once Flitt says it went through', function () {
        $subscription = dueSubscription($this);
        $end = $subscription->current_period_ends_at->copy();
        $this->flitt->recurring = 'timeout';
        runRenewals($this);

        $this->flitt->status = 'approved';
        $this->travel(1)->hours();
        runRenewals($this);

        expect(Payment::sole()->status)->toBe(ChargeStatus::Approved)
            ->and($subscription->fresh()->current_period_ends_at->equalTo($end->addMonthNoOverflow()))->toBeTrue()
            ->and($this->flitt->charges)->toHaveCount(1);
    });

    it('is tried again when Flitt never received it', function () {
        dueSubscription($this);
        $this->flitt->recurring = 'timeout';
        runRenewals($this);

        $this->flitt->status = 'not_found';
        $this->flitt->recurring = 'approved';
        $this->travel(1)->hours();
        runRenewals($this);
        $this->travel(25)->hours();
        runRenewals($this);

        expect($this->flitt->charges)->toHaveCount(2)
            ->and(Payment::where('status', ChargeStatus::Approved)->count())->toBe(1);
    });
});

describe('a renewal the bank takes its time over', function () {
    it('is not charged again however long it stays in processing', function () {
        dueSubscription($this);
        $this->flitt->recurring = 'processing';
        runRenewals($this);

        foreach (range(1, 3) as $day) {
            $this->travel(25)->hours();
            runRenewals($this);
        }

        expect($this->flitt->charges)->toHaveCount(1);
    });

    it('counts a decline that arrives by callback, and waits a day before the next try', function () {
        $subscription = dueSubscription($this);
        $this->flitt->recurring = 'processing';
        runRenewals($this);

        flittSays($this, Payment::sole(), 'declined');

        expect($subscription->fresh())
            ->failed_attempts->toBe(1)
            ->status->toBe(SubscriptionStatus::PastDue);

        $this->travel(2)->hours();
        runRenewals($this);

        expect($this->flitt->charges)->toHaveCount(1);
        Notification::assertSentTo($this->owner, BillingNotification::class);
    });

    it('counts a decline once, however often Flitt repeats it', function () {
        $subscription = dueSubscription($this);
        $this->flitt->recurring = 'processing';
        runRenewals($this);

        flittSays($this, Payment::sole(), 'declined');
        flittSays($this, Payment::sole(), 'declined');
        flittSays($this, Payment::sole(), 'declined');

        expect($subscription->fresh()->failed_attempts)->toBe(1);
    });

    it('does not undo a cancellation made while it was processing', function () {
        $subscription = dueSubscription($this);
        $this->flitt->recurring = 'processing';
        runRenewals($this);

        app(SubscriptionBilling::class)->cancel($subscription->fresh());
        flittSays($this, Payment::sole(), 'approved');

        expect($subscription->fresh()->cancel_at_period_end)->toBeTrue();
    });
});

describe('a payment the owner made at checkout', function () {
    beforeEach(function () {
        $this->actingAs($this->owner)->put(route('settings.plan.update'), ['plan' => 'business', 'period' => 'monthly']);
        $this->payment = Payment::sole();
    });

    it('is found and applied even when neither the callback nor the owner ever comes back', function () {
        $this->flitt->status = 'approved';
        $this->travel(1)->hours();
        runRenewals($this);

        expect($this->payment->fresh()->status)->toBe(ChargeStatus::Approved)
            ->and($this->shop->fresh()->subscription?->plan)->toBe(Plan::Business);
    });

    it('is left alone while the owner may still be typing their card in', function () {
        $this->flitt->status = 'approved';
        $this->travel(5)->minutes();
        runRenewals($this);

        expect($this->payment->fresh()->status)->toBe(ChargeStatus::Pending);
    });

    it('is applied when an approval follows a decline on the same order', function () {
        flittSays($this, $this->payment, 'declined');
        flittSays($this, $this->payment, 'approved');

        expect($this->payment->fresh()->status)->toBe(ChargeStatus::Approved)
            ->and($this->shop->fresh()->subscription?->plan)->toBe(Plan::Business);
    });

    it('is applied when an approval follows “expired”', function () {
        flittSays($this, $this->payment, 'expired');
        flittSays($this, $this->payment, 'approved');

        expect($this->payment->fresh()->status)->toBe(ChargeStatus::Approved);
    });

    it('stays approved when an older “declined” arrives late', function () {
        flittSays($this, $this->payment, 'approved');
        flittSays($this, $this->payment, 'declined');

        expect($this->payment->fresh()->status)->toBe(ChargeStatus::Approved);
    });

    it('gives one month however many times Flitt says approved', function () {
        flittSays($this, $this->payment, 'approved');
        $end = $this->shop->fresh()->subscription->current_period_ends_at;

        flittSays($this, $this->payment, 'approved');
        flittSays($this, $this->payment, 'approved');

        expect($this->shop->fresh()->subscription->current_period_ends_at->equalTo($end))->toBeTrue();
    });

    it('gives nothing when it is refunded before we ever heard it was paid', function () {
        flittSays($this, $this->payment, 'reversed');
        flittSays($this, $this->payment, 'approved');

        expect($this->shop->fresh()->subscription)->toBeNull();
    });
});

describe('cancelling and coming back', function () {
    it('does not charge an ended plan because the owner pressed resume', function () {
        dueSubscription($this, ['cancel_at_period_end' => true, 'current_period_ends_at' => now()->subMinutes(10)]);

        $this->actingAs($this->owner)->post(route('settings.plan.resume'));
        runRenewals($this);

        expect($this->flitt->charges)->toBeEmpty();
    });

    it('lets the owner buy the same plan again the moment it has ended', function () {
        dueSubscription($this, ['current_period_ends_at' => now()->subMinutes(10)]);

        $this->actingAs($this->owner)->put(route('settings.plan.update'), ['plan' => 'business', 'period' => 'monthly']);

        expect(Payment::where('kind', ChargeKind::Subscription)->count())->toBe(1);
    });

    it('charges normally when the owner resumes before the plan ends', function () {
        dueSubscription($this, ['cancel_at_period_end' => true]);

        $this->actingAs($this->owner)->post(route('settings.plan.resume'));
        runRenewals($this);

        expect($this->flitt->charges)->toHaveCount(1);
    });

    it('charges once when cancel and resume are pressed over and over', function () {
        dueSubscription($this);

        foreach (range(1, 3) as $round) {
            $this->actingAs($this->owner)->post(route('settings.plan.cancel'));
            $this->actingAs($this->owner)->post(route('settings.plan.resume'));
        }

        runRenewals($this);
        runRenewals($this);

        expect($this->flitt->charges)->toHaveCount(1);
    });

    it('keeps the AI to the last second of a cancelled plan, and not one after', function () {
        $subscription = dueSubscription($this, ['cancel_at_period_end' => true]);

        $this->travelTo($subscription->current_period_ends_at->copy()->subSecond());
        expect($subscription->fresh()->givesAi())->toBeTrue();

        $this->travelTo($subscription->current_period_ends_at->copy()->addSecond());
        expect($subscription->fresh()->givesAi())->toBeFalse();
    });
});

describe('renewal timing', function () {
    it('does not charge a minute before the last 3 days begin, and does a minute after', function () {
        dueSubscription($this, ['current_period_ends_at' => now()->addHours(72)->addMinute()]);

        runRenewals($this);
        expect($this->flitt->charges)->toBeEmpty();

        $this->travel(2)->minutes();
        runRenewals($this);
        expect($this->flitt->charges)->toHaveCount(1);
    });

    it('charges a year’s price for a yearly plan and adds a year', function () {
        $subscription = dueSubscription($this, ['period' => 'yearly']);
        $end = $subscription->current_period_ends_at->copy();

        runRenewals($this);

        expect(Payment::sole()->amount)->toBe(Plan::Business->yearlyPrice())
            ->and($subscription->fresh()->current_period_ends_at->equalTo($end->addYearNoOverflow()))->toBeTrue();
    });

    it('charges a dollar subscription in dollars', function () {
        dueSubscription($this, ['currency' => 'USD']);

        runRenewals($this);

        expect(Payment::sole())->currency->toBe('USD')->amount->toBe(11900);
    });

    it('renews a plan that ends on the 31st into a shorter month without skipping it', function () {
        $this->travelTo('2027-01-29 12:00:00');
        $subscription = dueSubscription($this, ['current_period_ends_at' => '2027-01-31 12:00:00']);

        runRenewals($this);

        expect($subscription->fresh()->current_period_ends_at->toDateString())->toBe('2027-02-28');
    });

    it('charges each shop once when several are due together', function () {
        dueSubscription($this);
        [, $other] = ownerWithShop();
        SavedCard::factory()->create(['shop_id' => $other->id]);
        Subscription::factory()->create(['shop_id' => $other->id, 'status' => SubscriptionStatus::Active, 'current_period_ends_at' => now()->addDay()]);

        runRenewals($this);
        runRenewals($this);

        expect($this->flitt->charges)->toHaveCount(2)
            ->and(Payment::pluck('shop_id')->unique())->toHaveCount(2);
    });

    it('stops trying a card after four declines, one a day', function () {
        $subscription = dueSubscription($this, ['current_period_ends_at' => now()->addHours(71)]);
        $this->flitt->recurring = 'declined';

        foreach (range(1, 24 * 7) as $hour) {
            runRenewals($this);
            $this->travel(61)->minutes();
        }

        expect($this->flitt->charges)->toHaveCount(4)
            ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Expired);
    });

    it('counts a charge Flitt refuses outright as a failed try', function () {
        $subscription = dueSubscription($this);
        $this->flitt->recurring = 'refused';

        runRenewals($this);

        expect(Payment::sole()->status)->toBe(ChargeStatus::Declined)
            ->and($subscription->fresh()->failed_attempts)->toBe(1);
    });
});

it('does not charge anyone whose account was deleted', function () {
    dueSubscription($this);
    $this->shop->delete();

    runRenewals($this);

    expect($this->flitt->charges)->toBeEmpty()
        ->and(SavedCard::count())->toBe(0);
});
