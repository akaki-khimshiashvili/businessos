<?php

namespace App\Console\Commands;

use App\Enums\Billing\ChargeStatus;
use App\Enums\Billing\SubscriptionStatus;
use App\Models\Payment;
use App\Models\Subscription;
use App\Services\Billing\PaymentRefunds;
use App\Services\Billing\SubscriptionBilling;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Charges the saved card once a paid period enters its last 3 days (config businessos.billing.renew_hours_before) and
 * retries declined ones once a day. Also starts plans that were paid for ahead, finishes refunds Flitt had not confirmed
 * yet, and tells owners whose plan has ended.
 */
#[Signature('billing:renew')]
#[Description('Renew subscriptions in the last days of their paid period')]
class RenewSubscriptions extends Command
{
    public function handle(SubscriptionBilling $billing, PaymentRefunds $refunds): int
    {
        if (! $billing->isEnabled()) {
            $this->components->warn('Flitt is not configured: nothing renewed.');

            return self::SUCCESS;
        }

        // First, so a refund that has gone through is applied before anything could be charged again.
        Payment::query()->where('status', ChargeStatus::Approved)->whereNotNull('refund_requested_at')
            ->each(fn (Payment $payment) => $refunds->settle($payment));

        // Then payments with no known outcome, for the same reason.
        $billing->reconcile();

        Subscription::query()->where('switch_at', '<=', now())
            ->each(fn (Subscription $subscription) => $billing->activateSwitch($subscription));

        $renewed = 0;
        $failed = 0;

        Subscription::query()
            ->with('shop')
            ->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::PastDue])
            ->where('current_period_ends_at', '<=', now()->addHours((int) config('businessos.billing.renew_hours_before')))
            ->where(fn (Builder $query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->each(function (Subscription $subscription) use ($billing, &$renewed, &$failed): void {
                $payment = $billing->renew($subscription);

                $payment?->status === ChargeStatus::Approved ? $renewed++ : $failed++;
            });

        // Paid periods that ended without a payment: the AI just stopped for these shops. Said once per period.
        Subscription::query()
            ->with('shop')
            ->where('current_period_ends_at', '<=', now())
            ->where(fn (Builder $query) => $query->whereNull('lapse_announced_for')->orWhereColumn('lapse_announced_for', '!=', 'current_period_ends_at'))
            ->each(fn (Subscription $subscription) => $billing->announceLapse($subscription));

        $this->components->info("Renewed {$renewed}, not renewed {$failed}.");

        return self::SUCCESS;
    }
}
