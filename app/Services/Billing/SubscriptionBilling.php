<?php

namespace App\Services\Billing;

use App\Enums\Billing\ChargeKind;
use App\Enums\Billing\ChargeStatus;
use App\Enums\Billing\SubscriptionStatus;
use App\Enums\Currency;
use App\Enums\Plan;
use App\Enums\ShopRole;
use App\Models\Payment;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\BillingNotification;
use App\Services\Assistant\AssistantAllowance;
use App\Services\Health\Alerter;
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
 *   (from a few days before), or right away once the month's AI chats run out. A new plan starts with all its AI chats.
 * - A day before a period ends the saved card is charged for the next one (billing:renew). A declined charge is
 *   retried daily. If the period ends unpaid the AI assistant stops (the rest of the app keeps working) until a
 *   payment succeeds; after config('businessos.billing.renewal_attempts') failures retrying stops (Expired).
 * - Extra AI chats are a one-off checkout.
 *
 * Flitt tells us the outcome twice (server callback and the owner's return to the app); applying it is idempotent.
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
     * - "now": no paid plan is running, this month's AI chats are used up, the new plan adds AI replies the current
     *   one lacks (Lite), or a clinic with no free doctor seat picks a plan with more. It starts today with all its AI chats; unused days of the old plan become extra time.
     * - "queue": the last days of the current plan (config billing.next_plan_days). It keeps working with its chats until
     *   it ends; then the new plan starts with fresh AI chats and the saved card is charged.
     * - "locked": earlier than that, with AI chats left. The owner can add extra chats meanwhile.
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

        $addsAiReplies = $plan->answersChats() && ! $subscription->plan->answersChats();
        $chatsUsedUp = $subscription->plan->answersChats() && ! $this->allowance->hasChatsLeft($shop);

        // A clinic with every doctor seat taken must be able to move up to add the next doctor.
        $needsDoctorSeats = $plan->doctorSeats() > $subscription->plan->doctorSeats() && ! $shop->hasFreeDoctorSeat();

        if ($addsAiReplies || $chatsUsedUp || $needsDoctorSeats) {
            return $now;
        }

        $opensOn = $subscription->current_period_ends_at->copy()->subDays((int) config('businessos.billing.next_plan_days'));

        if (now()->greaterThanOrEqualTo($opensOn)) {
            // Without a saved card the renewal could not charge for it: pay now instead (unused days still carry over).
            return $subscription->card_token !== null ? ['mode' => 'queue', 'opensOn' => null] : $now;
        }

        return ['mode' => 'locked', 'opensOn' => $opensOn];
    }

    /**
     * Sets the cheaper plan to start at the next renewal (or clears it when the owner goes back to the current plan).
     */
    public function scheduleChange(Subscription $subscription, Plan $plan, string $period): void
    {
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
     * Opens Flitt's checkout for a pack of extra AI chats.
     *
     * @throws FlittException
     */
    public function checkoutForTopUp(Shop $shop, User $user): string
    {
        $chats = (int) config('businessos.billing.top_up.ai_chats');
        $currency = self::currencyFor($shop);
        $price = Plan::amountIn(config('businessos.billing.top_up.price'), $currency) ?? 0;
        $payment = $this->newPayment($shop, $user, ChargeKind::TopUp, $price, ['ai_chats' => $chats], $currency);

        return $this->checkout($payment, $user, sprintf('BusinessOS +%d AI chats — %s', $chats, $shop->name), saveCard: false);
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

            // Already settled: Flitt repeats itself. Only a refund of an approved payment changes it later.
            if ($payment->status->isFinal() && ! ($payment->status === ChargeStatus::Approved && $status === ChargeStatus::Reversed)) {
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

        $shop = $subscription->shop;

        if ($subscription->card_token === null) {
            $this->registerFailure($subscription);

            return null;
        }

        // A charge still waiting at Flitt must not be repeated.
        $waiting = Payment::query()->where('shop_id', $shop->id)->where('kind', ChargeKind::Renewal)
            ->whereIn('status', [ChargeStatus::Pending, ChargeStatus::Processing])->where('created_at', '>', now()->subDay())->exists();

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
                'rectoken' => (string) $subscription->card_token,
                'server_callback_url' => $this->publicUrl('webhooks.flitt'),
            ]);
            $payment = $this->applyResult($result) ?? $payment;
        } catch (FlittException $exception) {
            $payment->update(['status' => ChargeStatus::Declined, 'failure_reason' => Str::limit($exception->getMessage(), 250)]);
            app(Alerter::class)->raise('billing.renewal_api', 'error', 'Renewals could not be charged at Flitt', $exception->getMessage(),
                ['flitt_error_code' => $exception->errorCode, 'hint' => 'Is recurring enabled on the merchant? Are the keys right?'], remindAfterMinutes: 360);
        }

        if (in_array($payment->status, [ChargeStatus::Declined, ChargeStatus::Expired], true)) {
            $this->registerFailure($subscription->refresh());
        }

        return $payment;
    }

    /**
     * Stops renewing: the plan works until the paid period ends.
     */
    public function cancel(Subscription $subscription): void
    {
        $subscription->update(['cancel_at_period_end' => true, 'pending_plan' => null, 'pending_period' => null]);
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
            $locked->update(['settings' => [...($locked->settings ?? []), 'ai_chat_credits' => $locked->aiChatCredits() + (int) $payment->ai_chats]]);
            Log::info('Extra AI chats bought', ['shop_id' => $shop->id, 'chats' => $payment->ai_chats, 'amount' => $payment->amount]);

            return;
        }

        $plan = $payment->plan ?? $shop->plan();
        $period = (string) ($payment->period ?? 'monthly');
        $subscription = Subscription::query()->where('shop_id', $shop->id)->lockForUpdate()->first();

        $endsAt = $payment->kind === ChargeKind::Renewal && $subscription !== null
            // Renewals continue from where the period ended, so paydays do not drift; after a long failed spell, from now.
            ? $this->addPeriod($subscription->current_period_ends_at->greaterThan(now()->subDays(2)) ? $subscription->current_period_ends_at : now(), $period)
            : $this->addPeriod(now(), $period)->addSeconds($this->leftoverSeconds($subscription, $plan, $period, Currency::tryFrom($payment->currency) ?? Currency::Gel));

        $card = $this->string($fields['rectoken'] ?? null);

        Subscription::query()->updateOrCreate(['shop_id' => $shop->id], [
            'plan' => $plan,
            'period' => $period,
            'currency' => $payment->currency,
            'status' => SubscriptionStatus::Active,
            'current_period_ends_at' => $endsAt,
            'pending_plan' => null,
            'pending_period' => null,
            'cancel_at_period_end' => false,
            'failed_attempts' => 0,
            'next_attempt_at' => null,
            ...($card !== null ? [
                'card_token' => $card,
                'card_mask' => $this->string($fields['masked_card'] ?? null),
                'card_type' => $this->string($fields['card_type'] ?? null),
            ] : []),
        ]);

        // A new plan (bought now, or a queued one starting at renewal) starts with all its AI chats.
        $isNewPlan = $payment->kind !== ChargeKind::Renewal || $subscription?->plan !== $plan;

        // A plan bought: the free trial (if any) is over, and the plan's own chats start.
        $shop->update(['settings' => [
            ...Shop::withoutTrial($shop->settings ?? []),
            'plan' => $plan->value,
            'billing_period' => $period,
            ...($isNewPlan ? ['ai_usage_from' => now()->toIso8601String()] : []),
        ]]);

        // Paid again: any decline or lapse alert for this shop is settled.
        $alerter = app(Alerter::class);
        $alerter->resolve("billing.declined.{$shop->id}");
        $alerter->resolve("billing.lapsed.{$shop->id}");
        Log::info($payment->kind === ChargeKind::Renewal ? 'Plan renewed' : 'Plan bought', ['shop_id' => $shop->id, 'plan' => $plan->value, 'period' => $period, 'amount' => $payment->amount, 'paid_until' => $endsAt->toDateTimeString()]);
    }

    /**
     * Time worth what was left of the old period, at the new plan's price (unused days are never lost on a switch).
     */
    private function leftoverSeconds(?Subscription $subscription, Plan $plan, string $period, Currency $currency): int
    {
        if ($subscription === null || ! $subscription->status->isUsable() || ! $subscription->current_period_ends_at->isFuture()) {
            return 0;
        }

        // Unused time in another currency cannot be valued here: a change of currency starts a fresh period.
        if ($subscription->billingCurrency() !== $currency) {
            return 0;
        }

        $oldLength = $this->periodSeconds($subscription->period);
        $leftValue = now()->diffInSeconds($subscription->current_period_ends_at) / $oldLength * Subscription::priceOf($subscription->plan, $subscription->period, $currency);
        $newPrice = Subscription::priceOf($plan, $period, $currency);

        return $newPrice > 0 ? (int) floor($leftValue / $newPrice * $this->periodSeconds($period)) : 0;
    }

    private function registerFailure(Subscription $subscription): void
    {
        $attempts = $subscription->failed_attempts + 1;
        $expired = $attempts >= (int) config('businessos.billing.renewal_attempts');

        $subscription->update([
            'failed_attempts' => $attempts,
            'status' => $expired ? SubscriptionStatus::Expired : SubscriptionStatus::PastDue,
            // The first retry lands at the end of the paid period (a day after the early attempt), then daily.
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
     * The paid period ended without a payment: the AI is now off. Tells the owner once per period, and the operators.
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
            $owner->notify(new BillingNotification($shop->id, 'lapsed', $subscription->current_period_ends_at->toIso8601String()));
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
     * @throws FlittException
     */
    private function checkout(Payment $payment, User $user, string $description, bool $saveCard): string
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
