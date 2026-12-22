<?php

namespace App\Services\Billing;

use App\Enums\Billing\ChargeKind;
use App\Enums\Billing\ChargeStatus;
use App\Enums\Billing\SubscriptionStatus;
use App\Enums\Currency;
use App\Enums\Plan;
use App\Enums\ShopRole;
use App\Models\Payment;
use App\Models\SavedCard;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\BillingNotification;
use App\Services\Assistant\AssistantAllowance;
use App\Services\Health\Alerter;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Paying for BusinessOS through Flitt.
 *
 * - Choosing a plan opens Flitt's checkout page. The approved payment starts a period (a month or a year) and saves the
 *   card (rectoken). Days left on a previous plan are not lost: their value is added to the new period.
 * - While a paid plan runs, another plan is bought by the rule in changeRule(): it starts when the current one ends
 *   (from a few days before), or right away once the month's AI replies run out. A new plan starts with all its AI replies.
 * - When a period enters its last 3 days (billing.renew_hours_before) the saved card is charged for the next one
 *   (billing:renew). The next period still begins where this one ends, and so does a different plan chosen for it. A
 *   declined charge is retried daily; after billing.renewal_attempts failures retrying stops (Expired). Whatever
 *   happens to the renewal, the AI works until the paid period ends and stops then (the rest of the app keeps working).
 * - A plan bought, or renewed, after the last one had ended starts on the day it is paid.
 * - Extra AI replies are a one-off checkout.
 * - The owner can save, change or remove the card at any time (checkoutForCard, removeCard).
 * - A refunded payment takes back what it gave (applyReversal); asking for one is in PaymentRefunds.
 *
 * Flitt tells us the outcome twice (server callback and the owner's return to the app); applying it is idempotent. When
 * neither arrives, or the answer to a renewal is lost, billing:renew asks Flitt (reconcile). A card is never charged
 * again while an earlier charge has no known outcome.
 */
class SubscriptionBilling
{
    public function __construct(private FlittClient $flitt, private AssistantAllowance $allowance) {}

    /**
     * The currency a shop is billed in: its running subscription's (renewals, upgrades and top-ups stay in it until the
     * paid period ends), else the shop's own.
     */
    public static function currencyFor(Shop $shop): Currency
    {
        $subscription = $shop->relationLoaded('subscription') ? $shop->subscription : $shop->subscription()->first();

        // A running plan keeps its currency until it ends; after that the shop pays in its own (maybe changed) currency.
        return $subscription !== null && $subscription->givesAi() ? $subscription->billingCurrency() : $shop->currency();
    }

    public function isEnabled(): bool
    {
        return $this->flitt->isConfigured();
    }

    /**
     * How another plan can be bought while a paid plan runs, so nothing paid for is wasted:
     *
     * - "now": no paid plan is running, this month's AI replies are used up, or a clinic with no free doctor seat picks
     *   a plan with more. It starts today with all its AI replies; unused days of the old plan become extra time.
     * - "queue": the last days of the current plan (config billing.next_plan_days). It keeps working with its replies until
     *   it ends; then the new plan starts with fresh AI replies and the saved card is charged.
     * - "locked": earlier than that, with AI replies left. The owner can add extra replies meanwhile.
     *
     * @return array{mode: 'now'|'queue'|'locked', opensOn: Carbon|null}
     */
    public function changeRule(Shop $shop, Plan $plan): array
    {
        $subscription = $shop->subscription;
        $now = ['mode' => 'now', 'opensOn' => null];

        if (! $this->isEnabled() || $subscription === null || $subscription->status !== SubscriptionStatus::Active || ! $subscription->current_period_ends_at->isFuture()) {
            return $now;
        }

        $repliesUsedUp = ! $this->allowance->hasRepliesLeft($shop);

        // A clinic with every doctor seat taken must be able to move up to add the next doctor.
        $needsDoctorSeats = $plan->doctorSeats() > $subscription->plan->doctorSeats() && ! $shop->hasFreeDoctorSeat();

        if ($repliesUsedUp || $needsDoctorSeats) {
            return $now;
        }

        $opensOn = $subscription->current_period_ends_at->copy()->subDays((int) config('businessos.billing.next_plan_days'));

        if (now()->greaterThanOrEqualTo($opensOn)) {
            // Without a saved card the renewal could not charge for it: pay now instead (unused days still carry over).
            return $shop->savedCard !== null ? ['mode' => 'queue', 'opensOn' => null] : $now;
        }

        return ['mode' => 'locked', 'opensOn' => $opensOn];
    }

    /**
     * Sets the cheaper plan to start at the next renewal (or clears it when the owner goes back to the current plan).
     */
    public function scheduleChange(Subscription $subscription, Plan $plan, string $period): void
    {
        // A plan an early renewal already paid for is not replaced or dropped here.
        if ($subscription->switch_at !== null) {
            $subscription->update(['cancel_at_period_end' => false]);

            return;
        }

        $isCurrent = $plan === $subscription->plan && $period === $subscription->period;

        $subscription->update([
            'pending_plan' => $isCurrent ? null : $plan,
            'pending_period' => $isCurrent ? null : $period,
            'cancel_at_period_end' => false,
        ]);
    }

    /**
     * Opens Flitt's checkout for a plan and returns the page to send the owner to.
     *
     * @throws FlittException
     */
    public function checkoutForPlan(Shop $shop, User $user, Plan $plan, string $period): string
    {
        $currency = self::currencyFor($shop);
        $payment = $this->newPayment($shop, $user, ChargeKind::Subscription, Subscription::priceOf($plan, $period, $currency), ['plan' => $plan, 'period' => $period], $currency);

        return $this->checkout($payment, $user, sprintf('BusinessOS %s (%s) — %s', $plan->label(), $period, $shop->name), saveCard: true);
    }

    /**
     * Opens Flitt's checkout for a pack of extra AI replies.
     *
     * @throws FlittException
     */
    public function checkoutForTopUp(Shop $shop, User $user): string
    {
        $replies = (int) config('businessos.billing.top_up.ai_replies');
        $currency = self::currencyFor($shop);
        $price = Plan::amountIn(config('businessos.billing.top_up.price'), $currency) ?? 0;
        $payment = $this->newPayment($shop, $user, ChargeKind::TopUp, $price, ['ai_replies' => $replies], $currency);

        return $this->checkout($payment, $user, sprintf('BusinessOS +%d AI replies — %s', $replies, $shop->name), saveCard: false);
    }

    /**
     * Opens Flitt's page for saving a card without buying anything: a small amount is held and released by Flitt. The
     * card it saves replaces the one on file.
     *
     * @throws FlittException
     */
    public function checkoutForCard(Shop $shop, User $user): string
    {
        $payment = $this->newPayment($shop, $user, ChargeKind::Card, (int) config('businessos.billing.card_check_amount'), [], self::currencyFor($shop));

        return $this->checkout($payment, $user, sprintf('BusinessOS card — %s', $shop->name), saveCard: true, extra: ['verification' => 'Y']);
    }

    /**
     * Forgets the shop's card: nothing is charged automatically until another is added. Flitt has no call to revoke a
     * token, so deleting our copy is what removes it.
     */
    public function removeCard(Shop $shop): void
    {
        SavedCard::query()->where('shop_id', $shop->id)->delete();
        $shop->unsetRelation('savedCard');
        Log::info('Saved card removed', ['shop_id' => $shop->id]);
    }

    /**
     * Applies what Flitt says about a payment (callback, the owner's return, or a renewal answer). Fields must be
     * signed by Flitt. Returns the payment, or null when the order is not ours.
     *
     * @param  array<string, mixed>  $fields
     */
    public function applyResult(array $fields): ?Payment
    {
        $orderId = (string) ($fields['order_id'] ?? '');

        return DB::transaction(function () use ($orderId, $fields): ?Payment {
            $payment = Payment::query()->where('order_id', $orderId)->lockForUpdate()->first();

            if ($payment === null) {
                Log::warning('Flitt result for an unknown order.', ['order_id' => $orderId]);

                return null;
            }

            $status = ChargeStatus::fromFlitt((string) ($fields['order_status'] ?? ''));

            if ($payment->kind === ChargeKind::Card) {
                return $this->applyCardResult($payment, $status, $fields);
            }

            if ($payment->status === ChargeStatus::Approved && $status === ChargeStatus::Reversed) {
                return $this->applyReversal($payment);
            }

            // Already settled: Flitt repeats itself. The exception is an approval after a decline or an expiry: the money
            // was taken after all (another try on the same checkout page), so it has to give what was paid for.
            $approvedAfterAll = $status === ChargeStatus::Approved && in_array($payment->status, [ChargeStatus::Declined, ChargeStatus::Expired], true);

            if ($payment->status->isFinal() && ! $approvedAfterAll) {
                return $payment;
            }

            if ($status === ChargeStatus::Approved && ((int) ($fields['amount'] ?? 0) !== $payment->amount || (string) ($fields['currency'] ?? '') !== $payment->currency)) {
                app(Alerter::class)->raise("billing.amount_mismatch.{$orderId}", 'critical', 'Flitt approved a different amount than we charged',
                    'The payment was NOT applied to the shop. Compare the order in the Flitt dashboard and refund or apply it by hand.',
                    ['order_id' => $orderId, 'expected' => $payment->amount, 'approved' => $fields['amount'] ?? null, 'currency' => $fields['currency'] ?? null], $payment->shop_id);
                $payment->update(['status' => ChargeStatus::Declined, 'failure_reason' => 'Amount or currency does not match.']);

                return $payment;
            }

            $payment->update([
                'status' => $status,
                'flitt_payment_id' => isset($fields['payment_id']) ? (string) $fields['payment_id'] : $payment->flitt_payment_id,
                'card_mask' => $this->string($fields['masked_card'] ?? null) ?? $payment->card_mask,
                'response_code' => $this->string($fields['response_code'] ?? null),
                'failure_reason' => $status === ChargeStatus::Approved ? null : Str::limit((string) ($this->string($fields['response_description'] ?? null) ?? $status->value), 250),
                'paid_at' => $status === ChargeStatus::Approved ? now() : $payment->paid_at,
            ]);

            if ($status === ChargeStatus::Approved && $payment->shop !== null) {
                $this->grant($payment, $payment->shop, $fields);
            }

            // Counted here, so a decline counts the same whether Flitt says it at once, by callback or when asked.
            if ($payment->kind === ChargeKind::Renewal && in_array($status, [ChargeStatus::Declined, ChargeStatus::Expired], true)) {
                $subscription = Subscription::query()->where('shop_id', $payment->shop_id)->lockForUpdate()->first();

                if ($subscription !== null) {
                    $this->registerFailure($subscription);
                }
            }

            return $payment;
        });
    }

    /**
     * Asks Flitt about payments we never heard the outcome of: a callback that did not arrive, a renewal whose answer
     * was lost, or one the bank is still working on. A checkout is given half an hour first, and asked about for 3 days.
     */
    public function reconcile(): void
    {
        Payment::query()
            ->whereIn('kind', [ChargeKind::Subscription, ChargeKind::TopUp, ChargeKind::Renewal])
            ->whereIn('status', [ChargeStatus::Pending, ChargeStatus::Processing])
            ->where('created_at', '<=', now()->subMinutes(30))
            ->where(fn ($query) => $query->where('kind', ChargeKind::Renewal)->orWhere('created_at', '>', now()->subDays(3)))
            ->each(fn (Payment $payment) => $this->reconcilePayment($payment));
    }

    private function reconcilePayment(Payment $payment): void
    {
        try {
            $order = $this->flitt->status($payment->order_id);
        } catch (FlittException $exception) {
            // 1018: Flitt has no such order, so the renewal request never reached it and nothing was charged.
            if ($exception->errorCode === '1018' && $payment->kind === ChargeKind::Renewal) {
                $payment->update(['status' => ChargeStatus::Expired, 'failure_reason' => 'The charge never reached Flitt.']);
            } elseif ($exception->errorCode !== '1018') {
                Log::warning('Could not check a payment at Flitt', ['order_id' => $payment->order_id, 'error' => $exception->getMessage()]);
            }

            return;
        }

        if (! $this->flitt->hasValidSignature($order) || (string) ($order['order_id'] ?? '') !== $payment->order_id) {
            Log::warning('Flitt answered a payment check with something we cannot trust', ['order_id' => $payment->order_id]);

            return;
        }

        $status = ChargeStatus::fromFlitt((string) ($order['order_status'] ?? ''));

        if ($status->isFinal()) {
            $this->applyResult($order);
        } elseif ($payment->kind === ChargeKind::Renewal && $payment->created_at->lessThan(now()->subDay())) {
            app(Alerter::class)->raise("billing.renewal_stuck.{$payment->order_id}", 'error', 'A renewal charge has had no outcome for a day',
                'The card is not charged again until this order is settled. Check it in the Flitt dashboard.',
                ['order_id' => $payment->order_id], $payment->shop_id, remindAfterMinutes: 60 * 24);
        }
    }

    /**
     * A payment was refunded in full (by the owner in the app, by us in Flitt's dashboard, or by the bank): it is marked
     * so and what it gave is taken back. Extra replies are removed; a plan goes back to what the shop had before the
     * payment, with renewal off so the card is not charged again. Safe to call twice.
     */
    public function applyReversal(Payment $payment): Payment
    {
        return DB::transaction(function () use ($payment): Payment {
            $payment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status !== ChargeStatus::Approved) {
                return $payment;
            }

            $payment->update(['status' => ChargeStatus::Reversed, 'refunded_at' => now(), 'failure_reason' => null]);
            $shop = $payment->shop_id === null ? null : Shop::query()->whereKey($payment->shop_id)->lockForUpdate()->first();

            if ($shop === null) {
                return $payment;
            }

            if ($payment->kind === ChargeKind::TopUp) {
                $shop->update(['settings' => [...($shop->settings ?? []), 'ai_reply_credits' => max(0, $shop->aiReplyCredits() - (int) $payment->ai_replies)]]);
            } elseif ($this->hasLaterPlanPayment($payment)) {
                app(Alerter::class)->raise("billing.old_refund.{$payment->order_id}", 'warning', "An older payment of {$shop->name} was refunded",
                    'A newer plan payment exists, so the plan was left as it is. Check what the shop should have.', ['order_id' => $payment->order_id], $shop->id);
            } else {
                $this->restoreBefore($payment, $shop);
            }

            Log::info('Payment refunded', ['shop_id' => $shop->id, 'order_id' => $payment->order_id, 'kind' => $payment->kind->value, 'amount' => $payment->amount]);

            foreach ($shop->recipients(ShopRole::Owner) as $owner) {
                $owner->notify(new BillingNotification($shop->id, 'refunded', now()->toIso8601String()));
            }

            return $payment;
        });
    }

    /**
     * Charges the saved card for the next period, or ends the subscription when the owner cancelled.
     */
    public function renew(Subscription $subscription): ?Payment
    {
        if ($subscription->cancel_at_period_end) {
            // Cancelled plans are not charged; they end exactly when the paid period does, not a day early.
            if (! $subscription->current_period_ends_at->isFuture()) {
                $subscription->update(['status' => SubscriptionStatus::Expired, 'next_attempt_at' => null]);
            }

            return null;
        }

        // An agreed price is paid outside the app: nothing to charge, the plan just ends when its days do.
        if ($subscription->renewalPlan()->isByAgreement()) {
            if (! $subscription->current_period_ends_at->isFuture()) {
                $subscription->update(['status' => SubscriptionStatus::Expired, 'next_attempt_at' => null]);
            }

            return null;
        }

        $shop = $subscription->shop;

        // While a refund is on its way nothing new is charged.
        if (Payment::query()->where('shop_id', $shop->id)->where('status', ChargeStatus::Approved)->whereNotNull('refund_requested_at')->exists()) {
            return null;
        }

        $card = $shop->savedCard()->first();

        if ($card === null) {
            $this->registerMissingCard($subscription);

            return null;
        }

        // A charge whose outcome is not known yet must not be repeated, however long it takes (see reconcile).
        $waiting = Payment::query()->where('shop_id', $shop->id)->where('kind', ChargeKind::Renewal)
            ->whereIn('status', [ChargeStatus::Pending, ChargeStatus::Processing])->exists();

        if ($waiting) {
            return null;
        }

        $plan = $subscription->renewalPlan();
        $period = $subscription->renewalPeriod();
        $currency = $subscription->billingCurrency();
        $payment = $this->newPayment($shop, null, ChargeKind::Renewal, Subscription::priceOf($plan, $period, $currency), ['plan' => $plan, 'period' => $period], $currency);

        try {
            $result = $this->flitt->chargeSavedCard([
                'order_id' => $payment->order_id,
                'order_desc' => sprintf('BusinessOS %s (%s) — %s', $plan->label(), $period, $shop->name),
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'rectoken' => $card->token,
                'server_callback_url' => $this->publicUrl('webhooks.flitt'),
            ]);
            $payment = $this->applyResult($result) ?? $payment;
        } catch (FlittException $exception) {
            app(Alerter::class)->raise('billing.renewal_api', 'error', 'Renewals could not be charged at Flitt', $exception->getMessage(),
                ['flitt_error_code' => $exception->errorCode, 'hint' => 'Is recurring enabled on the merchant? Are the keys right?'], remindAfterMinutes: 360);

            // No error code: the answer was lost or unreadable and the card may have been charged. It stays open until
            // reconcile has asked Flitt.
            if ($exception->errorCode === '') {
                return $payment;
            }

            $payment->update(['status' => ChargeStatus::Declined, 'failure_reason' => Str::limit($exception->getMessage(), 250)]);
            $this->registerFailure($subscription->refresh());
        }

        return $payment;
    }

    /**
     * Stops renewing: the plan works until the paid period ends.
     */
    public function cancel(Subscription $subscription): void
    {
        // A plan an early renewal already paid for still takes over on its day.
        $subscription->update(['cancel_at_period_end' => true, ...($subscription->switch_at === null ? ['pending_plan' => null, 'pending_period' => null] : [])]);
    }

    /**
     * The paid-ahead plan's day has come: it takes over, with all its AI replies.
     */
    public function activateSwitch(Subscription $subscription): void
    {
        DB::transaction(function () use ($subscription): void {
            $subscription = Subscription::query()->whereKey($subscription->id)->lockForUpdate()->first();

            if ($subscription === null || $subscription->switch_at === null || $subscription->switch_at->isFuture()) {
                return;
            }

            $plan = $subscription->renewalPlan();
            $period = $subscription->renewalPeriod();
            $subscription->update(['plan' => $plan, 'period' => $period, 'pending_plan' => null, 'pending_period' => null, 'switch_at' => null]);

            $shop = Shop::query()->whereKey($subscription->shop_id)->lockForUpdate()->firstOrFail();
            $shop->update(['settings' => [...($shop->settings ?? []), 'plan' => $plan->value, 'billing_period' => $period, 'ai_usage_from' => now()->toIso8601String()]]);
            Log::info('Paid-ahead plan started', ['shop_id' => $shop->id, 'plan' => $plan->value, 'period' => $period]);
        });
    }

    public function resume(Subscription $subscription): void
    {
        $subscription->update(['cancel_at_period_end' => false]);
    }

    /**
     * Admin: adds free days to the shop's paid period (making it active again when it had expired).
     */
    public function extend(Subscription $subscription, int $days): void
    {
        $from = $subscription->current_period_ends_at->isFuture() ? $subscription->current_period_ends_at : now();

        $subscription->update([
            'current_period_ends_at' => $from->copy()->addDays($days),
            'status' => SubscriptionStatus::Active,
            'failed_attempts' => 0,
            'next_attempt_at' => null,
        ]);
    }

    /**
     * What an approved payment gives the shop.
     *
     * @param  array<string, mixed>  $fields
     */
    private function grant(Payment $payment, Shop $shop, array $fields): void
    {
        if ($payment->kind === ChargeKind::TopUp) {
            $locked = Shop::query()->whereKey($shop->id)->lockForUpdate()->firstOrFail();
            $locked->update(['settings' => [...($locked->settings ?? []), 'ai_reply_credits' => $locked->aiReplyCredits() + (int) $payment->ai_replies]]);
            Log::info('Extra AI replies bought', ['shop_id' => $shop->id, 'replies' => $payment->ai_replies, 'amount' => $payment->amount]);

            return;
        }

        $plan = $payment->plan ?? $shop->plan();
        $period = (string) ($payment->period ?? 'monthly');
        $subscription = Subscription::query()->where('shop_id', $shop->id)->lockForUpdate()->first();
        $payment->update(['before' => $this->snapshot($subscription, $shop)]);

        // An early renewal continues where the running period ends. Once a period is over, what is paid starts today.
        $continues = $payment->kind === ChargeKind::Renewal && $subscription !== null && $subscription->current_period_ends_at->isFuture();

        $endsAt = $continues
            ? $this->addPeriod($subscription->current_period_ends_at, $period)
            : $this->addPeriod(now(), $period)->addSeconds($payment->kind === ChargeKind::Renewal ? 0 : $this->leftoverSeconds($subscription, $plan, $period, Currency::tryFrom($payment->currency) ?? Currency::Gel));

        // The checkout saves the card that paid. A renewal never brings back a card the owner has removed meanwhile.
        if ($payment->kind === ChargeKind::Subscription) {
            $this->storeCard($shop, $fields);
        }

        // A different plan paid for early waits for the running period to end (activateSwitch).
        if ($continues && ($plan !== $subscription->plan || $period !== $subscription->period)) {
            $subscription->update([
                'status' => SubscriptionStatus::Active,
                'switch_at' => $subscription->current_period_ends_at,
                'current_period_ends_at' => $endsAt,
                'pending_plan' => $plan,
                'pending_period' => $period,
                'failed_attempts' => 0,
                'next_attempt_at' => null,
            ]);
            $this->resolveAlerts($shop);
            Log::info('Plan renewed early, next plan paid for', ['shop_id' => $shop->id, 'plan' => $plan->value, 'period' => $period, 'amount' => $payment->amount, 'paid_until' => $endsAt->toDateTimeString()]);

            return;
        }

        Subscription::query()->updateOrCreate(['shop_id' => $shop->id], [
            'plan' => $plan,
            'period' => $period,
            'currency' => $payment->currency,
            'status' => SubscriptionStatus::Active,
            'current_period_ends_at' => $endsAt,
            'started_at' => $continues ? $subscription->started_at : now(),
            'switch_at' => null,
            'pending_plan' => null,
            'pending_period' => null,
            // A renewal that was on its way when the owner cancelled does not switch renewing back on.
            'cancel_at_period_end' => $payment->kind === ChargeKind::Renewal && (bool) $subscription?->cancel_at_period_end,
            'failed_attempts' => 0,
            'next_attempt_at' => null,
        ]);

        // A new plan (bought now, or a queued one starting at renewal) starts with all its AI replies.
        $isNewPlan = $payment->kind !== ChargeKind::Renewal || $subscription?->plan !== $plan;

        // A plan bought: the free trial (if any) is over, and the plan's own replies start.
        $shop->update(['settings' => [
            ...Shop::withoutTrial($shop->settings ?? []),
            'plan' => $plan->value,
            'billing_period' => $period,
            ...($isNewPlan ? ['ai_usage_from' => now()->toIso8601String()] : []),
        ]]);

        $this->resolveAlerts($shop);
        Log::info($payment->kind === ChargeKind::Renewal ? 'Plan renewed' : 'Plan bought', ['shop_id' => $shop->id, 'plan' => $plan->value, 'period' => $period, 'amount' => $payment->amount, 'paid_until' => $endsAt->toDateTimeString()]);
    }

    /**
     * Paid again: any decline or lapse alert for this shop is settled.
     */
    private function resolveAlerts(Shop $shop): void
    {
        $alerter = app(Alerter::class);
        $alerter->resolve("billing.declined.{$shop->id}");
        $alerter->resolve("billing.lapsed.{$shop->id}");
    }

    /**
     * A card-saving order. Flitt approves it and then releases the hold, so both "approved" and "reversed" carry a
     * good card. It is applied once: a repeated callback must not bring back a card the owner has since removed.
     *
     * @param  array<string, mixed>  $fields
     */
    private function applyCardResult(Payment $payment, ChargeStatus $status, array $fields): Payment
    {
        if ($payment->status->isFinal() || $payment->shop === null) {
            return $payment;
        }

        if (in_array($status, [ChargeStatus::Approved, ChargeStatus::Reversed], true)) {
            if ($this->storeCard($payment->shop, $fields)) {
                $payment->update(['status' => ChargeStatus::Approved, 'card_mask' => $this->string($fields['masked_card'] ?? null)]);
            }

            return $payment;
        }

        $payment->update([
            'status' => $status,
            'failure_reason' => in_array($status, [ChargeStatus::Declined, ChargeStatus::Expired], true) ? Str::limit((string) ($this->string($fields['response_description'] ?? null) ?? $status->value), 250) : null,
        ]);

        return $payment;
    }

    /**
     * Saves the card in Flitt's answer as the shop's card, and lets a renewal that was waiting for one go ahead at the
     * next run. A plan that has already ended is not charged by itself: the owner chooses a plan again.
     *
     * @param  array<string, mixed>  $fields
     */
    private function storeCard(Shop $shop, array $fields): bool
    {
        $token = $this->string($fields['rectoken'] ?? null);

        if ($token === null) {
            return false;
        }

        SavedCard::query()->updateOrCreate(['shop_id' => $shop->id], [
            'token' => $token,
            'mask' => $this->string($fields['masked_card'] ?? null),
            'type' => $this->string($fields['card_type'] ?? null),
        ]);
        $shop->unsetRelation('savedCard');

        $subscription = Subscription::query()->where('shop_id', $shop->id)->lockForUpdate()->first();

        if ($subscription !== null && $subscription->status !== SubscriptionStatus::Active) {
            $subscription->update([
                'status' => $subscription->current_period_ends_at->isFuture() ? SubscriptionStatus::Active : SubscriptionStatus::Expired,
                'failed_attempts' => 0,
                'next_attempt_at' => null,
            ]);
        }

        return true;
    }

    /**
     * What the shop has right before a plan payment is applied, for a refund to put back.
     *
     * @return array{subscription: array<string, mixed>|null, settings: array<string, mixed>}
     */
    private function snapshot(?Subscription $subscription, Shop $shop): array
    {
        return [
            'subscription' => $subscription === null ? null : [
                'plan' => $subscription->plan->value,
                'period' => $subscription->period,
                'currency' => $subscription->currency,
                'current_period_ends_at' => $subscription->current_period_ends_at->toIso8601String(),
                'started_at' => $subscription->started_at?->toIso8601String(),
                'switch_at' => $subscription->switch_at?->toIso8601String(),
                'pending_plan' => $subscription->pending_plan?->value,
                'pending_period' => $subscription->pending_period,
            ],
            'settings' => Arr::only($shop->settings ?? [], ['plan', 'billing_period', 'ai_usage_from', 'trial']),
        ];
    }

    private function hasLaterPlanPayment(Payment $payment): bool
    {
        return Payment::query()->where('shop_id', $payment->shop_id)->where('status', ChargeStatus::Approved)
            ->whereIn('kind', [ChargeKind::Subscription, ChargeKind::Renewal])
            ->where('paid_at', '>', $payment->paid_at)->exists();
    }

    /**
     * Puts the plan back to what it was before the refunded payment. A shop that had nothing goes back to its trial, or
     * to an ended plan; one that had paid time left keeps that time.
     */
    private function restoreBefore(Payment $payment, Shop $shop): void
    {
        $before = $payment->before ?? [];
        $previous = $before['subscription'] ?? null;
        $settings = Arr::except($shop->settings ?? [], ['ai_usage_from']);

        if (isset($before['settings'])) {
            $settings = [...Arr::except($settings, ['plan', 'billing_period', 'trial']), ...$before['settings']];
        }

        $shop->update(['settings' => $settings]);

        $subscription = Subscription::query()->where('shop_id', $shop->id)->lockForUpdate()->first();

        if ($subscription === null) {
            return;
        }

        if ($previous === null && isset($before['settings']['trial'])) {
            $subscription->delete();
            $shop->unsetRelation('subscription');

            return;
        }

        $endsAt = $previous !== null ? Carbon::parse($previous['current_period_ends_at']) : now();

        $subscription->forceFill([
            ...($previous !== null ? [
                'plan' => $previous['plan'],
                'period' => $previous['period'],
                'currency' => $previous['currency'],
                'started_at' => isset($previous['started_at']) ? Carbon::parse($previous['started_at']) : null,
            ] : []),
            'current_period_ends_at' => $endsAt,
            'switch_at' => isset($previous['switch_at']) ? Carbon::parse($previous['switch_at']) : null,
            'pending_plan' => $previous['pending_plan'] ?? null,
            'pending_period' => $previous['pending_period'] ?? null,
            'status' => $endsAt->isFuture() ? SubscriptionStatus::Active : SubscriptionStatus::Expired,
            'cancel_at_period_end' => true,
            'failed_attempts' => 0,
            'next_attempt_at' => null,
            // Already over: the owner is told about the refund, not that the plan ended.
            'lapse_announced_for' => $endsAt->isFuture() ? null : $endsAt,
        ])->save();
        $shop->unsetRelation('subscription');
    }

    /**
     * Time worth what was left of the old period, at the new plan's price (unused days are never lost on a switch).
     */
    private function leftoverSeconds(?Subscription $subscription, Plan $plan, string $period, Currency $currency): int
    {
        if ($subscription === null || ! $subscription->current_period_ends_at->isFuture()) {
            return 0;
        }

        // Unused time in another currency cannot be valued here: a change of currency starts a fresh period.
        if ($subscription->billingCurrency() !== $currency) {
            return 0;
        }

        // With a paid-ahead plan, the time left is part this plan and part the next one, each worth its own price.
        $switchAt = $subscription->switch_at !== null && $subscription->switch_at->isFuture() ? $subscription->switch_at : $subscription->current_period_ends_at;
        $leftValue = now()->diffInSeconds($switchAt) / $this->periodSeconds($subscription->period) * Subscription::priceOf($subscription->plan, $subscription->period, $currency)
            + $switchAt->diffInSeconds($subscription->current_period_ends_at) / $this->periodSeconds($subscription->renewalPeriod()) * Subscription::priceOf($subscription->renewalPlan(), $subscription->renewalPeriod(), $currency);
        $newPrice = Subscription::priceOf($plan, $period, $currency);

        return $newPrice > 0 ? (int) floor($leftValue / $newPrice * $this->periodSeconds($period)) : 0;
    }

    /**
     * The renewal is due and there is no card to charge. Nothing failed, so no attempt is used up: the owner is told
     * once, and adding a card lets the renewal go ahead. A period that is already over just ends.
     */
    private function registerMissingCard(Subscription $subscription): void
    {
        if (! $subscription->current_period_ends_at->isFuture()) {
            $subscription->update(['status' => SubscriptionStatus::Expired, 'next_attempt_at' => null]);

            return;
        }

        $isFirst = $subscription->status === SubscriptionStatus::Active;
        $subscription->update(['status' => SubscriptionStatus::PastDue, 'next_attempt_at' => now()->addDay()->min($subscription->current_period_ends_at)]);

        if ($isFirst) {
            foreach ($subscription->shop->recipients(ShopRole::Owner) as $owner) {
                $owner->notify(new BillingNotification($subscription->shop_id, 'no_card', $subscription->current_period_ends_at->toIso8601String()));
            }
        }
    }

    private function registerFailure(Subscription $subscription): void
    {
        $attempts = $subscription->failed_attempts + 1;
        $expired = $attempts >= (int) config('businessos.billing.renewal_attempts');

        $subscription->update([
            'failed_attempts' => $attempts,
            'status' => $expired ? SubscriptionStatus::Expired : SubscriptionStatus::PastDue,
            // Retried daily through the last days of the paid period.
            'next_attempt_at' => $expired ? null : now()->addDay(),
        ]);

        $shop = $subscription->shop;
        $reason = Payment::query()->where('shop_id', $shop->id)->where('kind', ChargeKind::Renewal)->latest('id')->value('failure_reason');

        app(Alerter::class)->raise("billing.declined.{$shop->id}", 'warning', $expired ? "Renewal stopped for {$shop->name}: the card failed {$attempts} times" : "Card declined for {$shop->name}",
            ($reason !== null ? "Reason: {$reason}\n" : '').($expired ? 'No more automatic attempts. The owner has to pay on the Plan page.' : "Attempt {$attempts}; retried tomorrow. The AI stops when the paid period ends."),
            ['plan' => $subscription->plan->value, 'paid_until' => $subscription->current_period_ends_at->toDateTimeString()], $shop->id, remindAfterMinutes: 60 * 24);

        // The owner hears about the first decline (the AI still works; they can still pay in time).
        if ($attempts === 1) {
            foreach ($shop->recipients(ShopRole::Owner) as $owner) {
                $owner->notify(new BillingNotification($shop->id, 'declined', $subscription->current_period_ends_at->toIso8601String()));
            }
        }
    }

    /**
     * The paid period is over (cancelled, or not paid): the AI is now off. Tells the owner once per period, and the
     * operators when it was not the owner's choice.
     */
    public function announceLapse(Subscription $subscription): void
    {
        if ($subscription->lapse_announced_for !== null && $subscription->lapse_announced_for->equalTo($subscription->current_period_ends_at)) {
            return;
        }

        $subscription->forceFill(['lapse_announced_for' => $subscription->current_period_ends_at])->save();
        $shop = $subscription->shop;

        Log::warning('Plan lapsed: the AI assistant is off for this shop', ['shop_id' => $shop->id, 'plan' => $subscription->plan->value, 'cancelled' => $subscription->cancel_at_period_end]);

        if (! $subscription->cancel_at_period_end) {
            app(Alerter::class)->raise("billing.lapsed.{$shop->id}", 'warning', "{$shop->name} lost the AI assistant: the plan was not paid",
                'The renewal did not go through by the end of the paid period. Everything else still works for them.', ['plan' => $subscription->plan->value], $shop->id, remindAfterMinutes: 60 * 24 * 3);
        }

        foreach ($shop->recipients(ShopRole::Owner) as $owner) {
            $owner->notify(new BillingNotification($shop->id, $subscription->cancel_at_period_end ? 'ended' : 'lapsed', $subscription->current_period_ends_at->toIso8601String()));
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function newPayment(Shop $shop, ?User $user, ChargeKind $kind, int $amount, array $attributes, Currency $currency): Payment
    {
        return Payment::query()->create([
            'shop_id' => $shop->id,
            'user_id' => $user?->id,
            'order_id' => 'bos_'.Str::lower((string) Str::ulid()),
            'kind' => $kind,
            'amount' => $amount,
            'currency' => $currency->value,
            'status' => ChargeStatus::Pending,
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, string>  $extra
     *
     * @throws FlittException
     */
    private function checkout(Payment $payment, User $user, string $description, bool $saveCard, array $extra = []): string
    {
        try {
            $checkout = $this->flitt->checkoutUrl(array_filter([
                'order_id' => $payment->order_id,
                'order_desc' => $description,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'lang' => $user->locale,
                'sender_email' => $user->email,
                'response_url' => $this->publicUrl('billing.flitt.return'),
                'server_callback_url' => $this->publicUrl('webhooks.flitt'),
                'required_rectoken' => $saveCard ? 'Y' : null,
                // An unfinished checkout page stops working after an hour.
                'lifetime' => 3600,
                ...$extra,
            ], fn (mixed $value): bool => $value !== null));
        } catch (FlittException $exception) {
            $payment->update(['status' => ChargeStatus::Declined, 'failure_reason' => Str::limit($exception->getMessage(), 250)]);

            throw $exception;
        }

        $payment->update(['flitt_payment_id' => $checkout['payment_id']]);

        return $checkout['checkout_url'];
    }

    /**
     * Flitt must reach these from the internet: always the configured APP_URL (the ngrok tunnel locally), never the
     * host the owner happens to browse on.
     */
    private function publicUrl(string $route): string
    {
        return rtrim((string) config('app.url'), '/').route($route, [], false);
    }

    private function addPeriod(Carbon $from, string $period): Carbon
    {
        return $period === 'yearly' ? $from->copy()->addYearNoOverflow() : $from->copy()->addMonthNoOverflow();
    }

    private function periodSeconds(string $period): int
    {
        return $period === 'yearly' ? 365 * 86400 : 30 * 86400;
    }

    private function string(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}
