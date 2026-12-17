<?php

namespace App\Services\Billing;

use App\Enums\Billing\ChargeKind;
use App\Enums\Billing\ChargeStatus;
use App\Models\Payment;
use App\Models\Shop;
use App\Services\Health\Alerter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Self-serve refunds: the owner can have their last payment (a plan, a renewal or extra AI replies) returned in full
 * within config('businessos.billing.refund_hours') of paying. The money goes back through Flitt to the card that paid.
 *
 * A refund is first marked as requested, then asked of Flitt. When the bank answers later, or the answer is lost on the
 * way, billing:renew finishes it (settle). What a refund takes back is SubscriptionBilling::applyReversal.
 */
class PaymentRefunds
{
    /** The money is on its way back and the plan or replies are taken back. */
    public const DONE = 'done';

    /** Asked for; Flitt has not confirmed it yet. */
    public const PROCESSING = 'processing';

    /** Flitt or the bank refused it. Nothing changed. */
    public const FAILED = 'failed';

    /** This payment cannot be refunded here: not the last one, too old, or already refunded. */
    public const NOT_ALLOWED = 'not_allowed';

    public function __construct(private FlittClient $flitt, private SubscriptionBilling $billing) {}

    /**
     * The payment the owner can refund right now: their last one, while it is fresh enough.
     */
    public function refundable(Shop $shop): ?Payment
    {
        $payment = $this->lastPayment($shop);

        return $payment !== null && $payment->refund_requested_at === null && $payment->paid_at?->greaterThan(now()->subHours($this->hours())) ? $payment : null;
    }

    /**
     * The payment whose refund was asked for and is not confirmed yet.
     */
    public function inProgress(Shop $shop): ?Payment
    {
        return Payment::query()->where('shop_id', $shop->id)->where('status', ChargeStatus::Approved)->whereNotNull('refund_requested_at')->first();
    }

    public function hours(): int
    {
        return (int) config('businessos.billing.refund_hours');
    }

    /**
     * Refunds the given payment if it is still the shop's refundable one.
     *
     * @return self::DONE|self::PROCESSING|self::FAILED|self::NOT_ALLOWED
     */
    public function refund(Shop $shop, int $paymentId): string
    {
        $payment = DB::transaction(function () use ($shop, $paymentId): ?Payment {
            // One refund decision at a time per shop: two clicks cannot both get through.
            Shop::query()->whereKey($shop->id)->lockForUpdate()->first();

            if ($this->inProgress($shop) !== null) {
                return null;
            }

            $payment = $this->refundable($shop);

            if ($payment === null || $payment->id !== $paymentId) {
                return null;
            }

            $payment->update(['refund_requested_at' => now()]);

            return $payment;
        });

        if ($payment === null) {
            return self::NOT_ALLOWED;
        }

        Log::info('Owner asked for a refund', ['shop_id' => $shop->id, 'order_id' => $payment->order_id]);

        return $this->send($payment);
    }

    /**
     * Finishes a refund that was still open: applies it if Flitt has reversed the order, asks again if not (the same
     * reverse_id, so it cannot be paid out twice), and hands it to the operators after a day.
     */
    public function settle(Payment $payment): void
    {
        try {
            $order = $this->flitt->status($payment->order_id);
        } catch (FlittException $exception) {
            Log::warning('Could not check a refund at Flitt', ['order_id' => $payment->order_id, 'error' => $exception->getMessage()]);

            return;
        }

        if (! $this->flitt->hasValidSignature($order)) {
            Log::warning('Flitt answered a refund check with an invalid signature', ['order_id' => $payment->order_id]);

            return;
        }

        if ($this->isReversed($payment, $order)) {
            $this->billing->applyReversal($payment);

            return;
        }

        if ($payment->refund_requested_at?->lessThan(now()->subDay())) {
            $this->giveUp($payment, 'Flitt has not confirmed this refund for a day.');

            return;
        }

        $this->send($payment);
    }

    /**
     * @return self::DONE|self::PROCESSING|self::FAILED
     */
    private function send(Payment $payment): string
    {
        try {
            $answer = $this->flitt->reverse($payment->order_id, $payment->amount, $payment->currency);
        } catch (FlittException $exception) {
            // No error code: the answer was lost or unreadable, and the refund may have happened. It is checked later.
            if ((string) $exception->errorCode === '') {
                Log::warning('A refund got no clear answer from Flitt', ['order_id' => $payment->order_id, 'error' => $exception->getMessage()]);

                return self::PROCESSING;
            }

            $this->giveUp($payment, $exception->getMessage());

            return self::FAILED;
        }

        $status = (string) ($answer['reverse_status'] ?? '');

        if (in_array($status, ['approved', 'reversed'], true)) {
            $this->billing->applyReversal($payment);

            return self::DONE;
        }

        if (in_array($status, ['declined', 'expired'], true)) {
            $this->giveUp($payment, 'The bank declined the refund.');

            return self::FAILED;
        }

        return self::PROCESSING;
    }

    private function giveUp(Payment $payment, string $reason): void
    {
        $payment->update(['refund_requested_at' => null]);
        app(Alerter::class)->raise("billing.refund_failed.{$payment->order_id}", 'critical', 'A refund an owner asked for did not go through',
            "{$reason}\nCheck the order in the Flitt dashboard and refund it by hand if it is owed.",
            ['order_id' => $payment->order_id, 'amount' => $payment->amount, 'currency' => $payment->currency], $payment->shop_id);
    }

    /**
     * @param  array<string, mixed>  $order
     */
    private function isReversed(Payment $payment, array $order): bool
    {
        return (string) ($order['order_id'] ?? '') === $payment->order_id
            && (($order['order_status'] ?? '') === 'reversed' || (int) ($order['reversal_amount'] ?? 0) >= $payment->amount);
    }

    private function lastPayment(Shop $shop): ?Payment
    {
        return Payment::query()->where('shop_id', $shop->id)->where('status', ChargeStatus::Approved)->whereNotNull('paid_at')
            ->whereIn('kind', [ChargeKind::Subscription, ChargeKind::Renewal, ChargeKind::TopUp])
            ->latest('paid_at')->latest('id')->first();
    }
}
