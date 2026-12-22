<?php

namespace App\Http\Controllers;

use App\Enums\Billing\ChargeKind;
use App\Enums\Billing\ChargeStatus;
use App\Enums\Billing\SubscriptionStatus;
use App\Enums\Currency;
use App\Enums\Plan;
use App\Http\Requests\Settings\UpdatePlanRequest;
use App\Models\Payment;
use App\Models\Shop;
use App\Models\Subscription;
use App\Services\Assistant\AssistantAllowance;
use App\Services\Billing\FlittClient;
use App\Services\Billing\FlittException;
use App\Services\Billing\PaymentRefunds;
use App\Services\Billing\SubscriptionBilling;
use App\Services\Health\Alerter;
use App\Support\Tenancy\CurrentShop;
use App\Support\Terms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The shop's plan: the catalog of plans, this month's AI replies, and switching plans or adding replies.
 *
 * With Flitt configured, choosing a plan or extra replies opens Flitt's checkout (see SubscriptionBilling). Without it,
 * switching and top-ups are free where billing.self_serve is on (local and test machines); elsewhere the page shows the
 * plans and says payment is coming.
 */
class PlanController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private SubscriptionBilling $billing, private PaymentRefunds $refunds) {}

    public function show(Request $request, AssistantAllowance $allowance, FlittClient $flitt): Response
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);
        $shop->loadMissing(['subscription', 'savedCard']);

        $current = $shop->plan();
        $topUp = config('businessos.billing.top_up');
        $currency = SubscriptionBilling::currencyFor($shop);
        $sale = $this->sale($currency, Plan::forType($shop->business_type));

        return Inertia::render('Settings/Plan', [
            // What every price on the page is in: the subscription's currency, else the shop's.
            'currency' => $currency->value,
            'current' => [
                'plan' => $current->value,
                'period' => $shop->paysYearly() ? 'yearly' : 'monthly',
                // A custom number of AI replies (bigger shops) instead of the plan's.
                'isCustom' => isset($shop->settings['ai_replies_per_month']),
            ],
            'plans' => array_map(fn (Plan $plan): array => [
                'id' => $plan->value,
                'name' => __($plan->label()),
                'pitch' => __($plan->pitch()),
                'monthly' => $plan->monthlyPrice($currency),
                // Crossed out next to the price while the sale runs.
                'regular' => $sale !== null ? $plan->regularPrice($currency) : null,
                'yearly' => $plan->yearlyPrice($currency),
                'aiReplies' => $plan->aiReplies(),
                // People besides the owner (null: no limit) and AI ads advice a month: they grow with the plan.
                'teamSeats' => $plan->teamSeats(),
                // Clinic plans only (null on shop plans).
                'doctorSeats' => $plan->doctorSeats(),
                'aiAdvice' => $plan->aiAdvicePerMonth(),
                // Products for sale at once (null on clinic plans).
                'productLimit' => $plan->productLimit(),
                // How it can be bought now while a paid plan runs (see SubscriptionBilling::changeRule).
                'change' => $this->changeProps($shop, $plan),
                'byAgreement' => $plan->isByAgreement(),
                'popular' => $plan->isPopular(),
            ], Plan::forType($shop->business_type)),
            'usage' => $allowance->usage($shop),
            // The free trial: running (days and replies left), or ended without a plan. Null once a plan is bought.
            'trial' => $this->trialProps($shop),
            'topUp' => ['aiReplies' => (int) $topUp['ai_replies'], 'price' => Plan::amountIn($topUp['price'], $currency) ?? 0],
            'sale' => $sale,
            'freeMonths' => 12 - (int) config('businessos.billing.yearly_months'),
            // The price is agreed with us (clinics): nothing is listed or bought here.
            'byAgreement' => $current->isByAgreement(),
            'selfServe' => $this->billing->isEnabled() || (bool) config('businessos.billing.self_serve'),
            // "flitt": owners pay at Flitt's checkout; "free": switching is free (local); "off": coming soon.
            'billing' => [
                'mode' => $this->billing->isEnabled() ? 'flitt' : ((bool) config('businessos.billing.self_serve') ? 'free' : 'off'),
                'testMode' => $this->billing->isEnabled() && $flitt->isTestMode(),
            ],
            'subscription' => $this->subscriptionProps($shop->subscription),
            // The card renewals are charged to: its name and last 4 digits only.
            'card' => $shop->savedCard !== null ? ['brand' => $shop->savedCard->brand(), 'lastFour' => $shop->savedCard->lastFour()] : null,
            'refund' => $this->refundProps($shop),
            // The payment the owner just came back from (Flitt's return sends ?payment=…).
            'returnedPayment' => $this->returnedPayment($shop, $request->query('payment')),
            'payments' => Payment::query()->where('shop_id', $shop->id)->whereNotNull('paid_at')->latest('paid_at')->limit(6)->get()
                ->map(fn (Payment $payment): array => [
                    'id' => $payment->id,
                    'description' => $this->describe($payment),
                    'amount' => $payment->amount,
                    'currency' => $payment->currency,
                    'paidOn' => $payment->paid_at?->locale(app()->getLocale())->translatedFormat('j M Y'),
                    'card' => $payment->card_mask !== null && preg_match('/(\d{4})$/', $payment->card_mask, $digits) === 1 ? '•••• '.$digits[1] : null,
                    'refunded' => $payment->status === ChargeStatus::Reversed,
                ])->all(),
        ]);
    }

    public function update(UpdatePlanRequest $request): HttpResponse
    {
        $shop = $this->currentShop->get();
        $plan = Plan::from($request->validated('plan'));
        $period = (string) $request->validated('period');

        if ($plan->isByAgreement()) {
            Inertia::flash('error', __('The price of this plan is agreed with us. Write to us and we will set it up.'));

            return back();
        }

        // A plan with fewer doctor seats than the clinic has active doctors is refused.
        $seats = $plan->doctorSeats();

        if ($seats !== null && ($doctors = $shop->activeDoctorCount()) > $seats) {
            Inertia::flash('error', Terms::current()->t(':plan allows :count doctors and you have :doctors active. Deactivate doctors first, or choose a bigger plan.', [
                'plan' => __($plan->label()),
                'count' => $seats,
                'doctors' => $doctors,
            ]));

            return back();
        }

        if ($this->billing->isEnabled()) {
            return $this->changeThroughFlitt($shop, $request, $plan, $period);
        }

        $this->ensureSelfServe();
        // Bought (for free on this machine): the trial is over and the plan starts with all its replies.
        $shop->update(['settings' => [
            ...Shop::withoutTrial($shop->settings ?? []),
            'plan' => $plan->value,
            'billing_period' => $period,
            ...($shop->trial() !== null ? ['ai_usage_from' => now()->toIso8601String()] : []),
        ]]);
        Log::info('Plan switched without payment (free switching on this machine)', ['shop_id' => $shop->id, 'plan' => $plan->value, 'period' => $period]);

        Inertia::flash('success', __('You are on :plan now.', ['plan' => __($plan->label())]));

        return back();
    }

    /**
     * Adds a pack of extra AI replies. They never expire: the assistant uses them once the plan's replies for the month run out.
     */
    public function topUp(Request $request): HttpResponse
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        // Extra replies come on top of a plan: on the free trial (or after it) the way on is buying one.
        if ($shop->trial() !== null) {
            Inertia::flash('error', __('Extra AI replies come on top of a plan. Choose a plan first.'));

            return back();
        }

        if ($this->billing->isEnabled()) {
            return $this->toCheckout(fn (): string => $this->billing->checkoutForTopUp($shop, $request->user()));
        }

        $this->ensureSelfServe();

        $replies = (int) config('businessos.billing.top_up.ai_replies');
        $shop->update(['settings' => [...($shop->settings ?? []), 'ai_reply_credits' => $shop->aiReplyCredits() + $replies]]);

        Inertia::flash('success', __(':count extra AI replies added. They do not expire.', ['count' => number_format($replies, 0, '.', ' ')]));

        return back();
    }

    /**
     * Stops renewing at the end of the paid period.
     */
    public function cancel(): RedirectResponse
    {
        $subscription = $this->ownSubscription();
        $this->billing->cancel($subscription);
        Log::info('Owner cancelled plan renewal', ['shop_id' => $subscription->shop_id, 'ends_at' => $subscription->current_period_ends_at->toIso8601String()]);

        Inertia::flash('success', __('Your plan will not renew. It works until :date.', ['date' => $this->date($subscription->current_period_ends_at)]));

        return back();
    }

    public function resume(): RedirectResponse
    {
        $subscription = $this->ownSubscription();

        // Resuming only undoes a cancellation. Once the period is over, coming back is a new purchase at checkout.
        if (! $subscription->givesAi()) {
            Inertia::flash('error', __('Your plan has already ended. Choose a plan to start again.'));

            return back();
        }

        $this->billing->resume($subscription);
        Log::info('Owner turned plan renewal back on', ['shop_id' => $subscription->shop_id]);

        Inertia::flash('success', __('Your plan renews again.'));

        return back();
    }

    /**
     * Sends the owner to Flitt to save a card (or a different one): renewals are charged to it.
     */
    public function addCard(Request $request): HttpResponse
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);
        abort_unless($this->billing->isEnabled(), 403, __('Online payment is coming soon.'));

        return $this->toCheckout(fn (): string => $this->billing->checkoutForCard($shop, $request->user()));
    }

    public function removeCard(): RedirectResponse
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);
        $this->billing->removeCard($shop);

        Inertia::flash('success', __('Your card was removed. Nothing will be charged to it.'));

        return back();
    }

    /**
     * Returns the owner's last payment in full, while it is fresh enough.
     */
    public function refund(Request $request): RedirectResponse
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);
        $validated = $request->validate(['payment' => ['required', 'integer']]);
        abort_unless($this->billing->isEnabled(), 403);

        match ($this->refunds->refund($shop, (int) $validated['payment'])) {
            PaymentRefunds::DONE => Inertia::flash('success', __('Refunded. The full amount is on its way back to your card.')),
            PaymentRefunds::PROCESSING => Inertia::flash('success', __('Your refund is being processed. We will tell you when it is done.')),
            PaymentRefunds::FAILED => Inertia::flash('error', __('The refund did not go through. We have been told and will look at it; you can also write to us.')),
            PaymentRefunds::NOT_ALLOWED => Inertia::flash('error', __('This payment can no longer be refunded here.')),
        };

        return back();
    }

    private function changeThroughFlitt(Shop $shop, Request $request, Plan $plan, string $period): HttpResponse
    {
        $subscription = $shop->subscription;
        $isCurrent = $subscription !== null && $subscription->status === SubscriptionStatus::Active && $subscription->givesAi() && $plan === $subscription->plan && $period === $subscription->period;

        // Going back to the plan already paid for drops a planned change: nothing to pay.
        if ($isCurrent) {
            $this->billing->scheduleChange($subscription, $plan, $period);
            Inertia::flash('success', __('You stay on :plan.', ['plan' => __($plan->label())]));

            return back();
        }

        $rule = $this->billing->changeRule($shop, $plan);

        // A paid plan is running with AI replies left: the next one can be bought in its last days (the page says when).
        if ($rule['mode'] === 'locked') {
            Inertia::flash('error', __('You already have :plan until :date. You can buy your next plan from :opens, or as soon as this month’s AI replies run out.', [
                'plan' => __($subscription->plan->label()),
                'date' => $this->date($subscription->current_period_ends_at),
                'opens' => $this->date($rule['opensOn']),
            ]));

            return back();
        }

        // The last days of the current plan: it keeps working with its replies, the new one starts when it ends.
        if ($rule['mode'] === 'queue') {
            $this->billing->scheduleChange($subscription, $plan, $period);
            Log::info('Next plan queued for the renewal', ['shop_id' => $shop->id, 'plan' => $plan->value, 'period' => $period]);
            Inertia::flash('success', __(':plan starts on :date, when your current plan ends.', ['plan' => __($plan->label()), 'date' => $this->date($subscription->current_period_ends_at)]));

            return back();
        }

        return $this->toCheckout(fn (): string => $this->billing->checkoutForPlan($shop, $request->user(), $plan, $period));
    }

    /**
     * Sends the browser to Flitt's checkout page (a full page visit, outside Inertia).
     *
     * @param  callable(): string  $checkout
     */
    private function toCheckout(callable $checkout): HttpResponse
    {
        try {
            return Inertia::location($checkout());
        } catch (FlittException $exception) {
            app(Alerter::class)->raise('billing.checkout_failed', 'error', 'Owners cannot open the payment page', $exception->getMessage(),
                ['flitt_error_code' => $exception->errorCode], $this->currentShop->id(), remindAfterMinutes: 30);
            Inertia::flash('error', __('The payment page could not be opened. Please try again in a minute.'));

            return back();
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function subscriptionProps(?Subscription $subscription): ?array
    {
        if ($subscription === null) {
            return null;
        }

        return [
            'status' => $subscription->status->value,
            'plan' => $subscription->plan->value,
            'period' => $subscription->period,
            'endsOn' => $this->date($subscription->current_period_ends_at),
            'startedOn' => $subscription->started_at !== null ? $this->date($subscription->started_at) : null,
            // When a plan already paid for by an early renewal takes over.
            'switchOn' => $subscription->switch_at !== null ? $this->date($subscription->switch_at) : null,
            // The card is charged when the period enters its last 3 days.
            'renewsOn' => $this->date($subscription->renewsAt()),
            // False once the period ended unpaid: the AI is off until a payment goes through.
            'aiActive' => $subscription->givesAi(),
            'cancelAtPeriodEnd' => $subscription->cancel_at_period_end,
            'pendingPlan' => $subscription->pending_plan !== null ? __($subscription->pending_plan->label()) : null,
            'pendingPlanId' => $subscription->pending_plan?->value,
            'planName' => __($subscription->plan->label()),
            'pendingPeriod' => $subscription->pending_period,
            'renewalAmount' => Subscription::priceOf($subscription->renewalPlan(), $subscription->renewalPeriod(), $subscription->billingCurrency()),
            'currency' => $subscription->billingCurrency()->value,
        ];
    }

    /**
     * The refund the owner can ask for now, or the one already on its way.
     *
     * @return array{processing: bool, paymentId: int, description: string, kind: string, amount: int, currency: string, until: string}|null
     */
    private function refundProps(Shop $shop): ?array
    {
        if (! $this->billing->isEnabled()) {
            return null;
        }

        $inProgress = $this->refunds->inProgress($shop);
        $payment = $inProgress ?? $this->refunds->refundable($shop);

        if ($payment === null || $payment->paid_at === null) {
            return null;
        }

        return [
            'processing' => $inProgress !== null,
            'paymentId' => $payment->id,
            'description' => $this->describe($payment),
            'kind' => $payment->kind->value,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'until' => $payment->paid_at->copy()->addHours($this->refunds->hours())->setTimezone($shop->timezone())->locale(app()->getLocale())->translatedFormat('j F, H:i'),
        ];
    }

    /**
     * @return array{plan: string, planId: string, endsOn: string, daysLeft: int, ended: bool, repeat: bool, aiReplies: int}|null
     */
    private function trialProps(Shop $shop): ?array
    {
        $trial = $shop->trial();

        if ($trial === null) {
            return null;
        }

        $plan = $shop->trialPlan();
        $endsAt = $shop->trialEndsAt();

        return [
            'plan' => __($plan->label()),
            'planId' => $plan->value,
            'endsOn' => $this->date($endsAt),
            // Whole days left, counting today: "1 day left" on the last day.
            'daysLeft' => $shop->isOnTrial() ? max(1, (int) ceil(now()->diffInDays($endsAt))) : 0,
            'ended' => $shop->trialHasEnded(),
            // The phone number already had a trial: this shop starts without one.
            'repeat' => (bool) ($trial['repeat'] ?? false),
            'aiReplies' => (int) $trial['ai_replies'],
        ];
    }

    /**
     * @return array{mode: string, opensOn: string|null}
     */
    private function changeProps(Shop $shop, Plan $plan): array
    {
        $rule = $this->billing->changeRule($shop, $plan);

        return ['mode' => $rule['mode'], 'opensOn' => $rule['opensOn'] !== null ? $this->date($rule['opensOn']) : null];
    }

    /**
     * @return array{status: string, kind: string}|null
     */
    private function returnedPayment(Shop $shop, mixed $orderId): ?array
    {
        if (! is_string($orderId) || $orderId === '') {
            return null;
        }

        $payment = Payment::query()->where('shop_id', $shop->id)->where('order_id', $orderId)->first();

        return $payment === null ? null : ['status' => $payment->status->value, 'kind' => $payment->kind->value];
    }

    private function describe(Payment $payment): string
    {
        return match ($payment->kind) {
            ChargeKind::TopUp => __('+:count AI replies', ['count' => number_format((int) $payment->ai_replies, 0, '.', ' ')]),
            default => __(':plan plan', ['plan' => __(($payment->plan ?? Plan::Start)->label())]).' · '.($payment->period === 'yearly' ? __('Yearly') : __('Monthly')),
        };
    }

    private function ownSubscription(): Subscription
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        return $shop->subscription ?? abort(404);
    }

    private function date(Carbon $date): string
    {
        return $date->locale(app()->getLocale())->translatedFormat('j F Y');
    }

    /**
     * The sale behind the crossed-out prices: its name and last day. Null when no plan is on sale or it has ended.
     *
     * @param  list<Plan>  $plans
     * @return array{label: string, endsOn: string|null}|null
     */
    private function sale(Currency $currency, array $plans): ?array
    {
        $endsOn = config('businessos.billing.sale.ends_on');
        $ended = $endsOn !== null && now()->startOfDay()->greaterThan(Carbon::parse($endsOn));
        $onSale = collect($plans)->contains(fn (Plan $plan): bool => $plan->regularPrice($currency) !== null);

        if ($ended || ! $onSale) {
            return null;
        }

        return [
            'label' => __((string) config('businessos.billing.sale.label')),
            'endsOn' => $endsOn !== null ? Carbon::parse($endsOn)->locale(app()->getLocale())->translatedFormat('j F') : null,
        ];
    }

    /**
     * Without online payment, a live server must not hand out plans for free.
     */
    private function ensureSelfServe(): void
    {
        abort_unless((bool) config('businessos.billing.self_serve'), 403, __('Online payment is coming soon.'));
    }
}
