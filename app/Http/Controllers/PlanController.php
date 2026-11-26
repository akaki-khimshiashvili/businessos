<?php

namespace App\Http\Controllers;

use App\Enums\Plan;
use App\Http\Requests\Settings\UpdatePlanRequest;
use App\Services\Assistant\AssistantAllowance;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The shop's plan: the catalog of plans, this month's AI chats, and switching plans or adding chats.
 *
 * Online payment is not connected yet: switching and top-ups work only where billing.self_serve is on (local and test
 * machines). Elsewhere the page shows the plans and says payment is coming.
 */
class PlanController extends Controller
{
    public function __construct(private CurrentShop $currentShop) {}

    public function show(AssistantAllowance $allowance): Response
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        $current = $shop->plan();
        $topUp = config('businessos.billing.top_up');
        $sale = $this->sale();

        return Inertia::render('Settings/Plan', [
            'current' => [
                'plan' => $current->value,
                'period' => $shop->paysYearly() ? 'yearly' : 'monthly',
                // A custom number of AI chats (bigger shops) instead of the plan's.
                'isCustom' => isset($shop->settings['ai_chats_per_month']),
            ],
            'plans' => array_map(fn (Plan $plan): array => [
                'id' => $plan->value,
                'name' => __($plan->label()),
                'pitch' => __($plan->pitch()),
                'monthly' => $plan->monthlyPrice(),
                // Crossed out next to the price while the sale runs.
                'regular' => $sale !== null ? $plan->regularPrice() : null,
                'yearly' => $plan->yearlyPrice(),
                'aiChats' => $plan->aiChats(),
                'popular' => $plan->isPopular(),
            ], Plan::cases()),
            'usage' => [
                'used' => $allowance->used(),
                'allowance' => $shop->aiChatsPerMonth(),
                // Extra chats bought and not used yet: they never expire.
                'credits' => $shop->aiChatCredits(),
                'resetsOn' => now()->addMonthNoOverflow()->startOfMonth()->locale(app()->getLocale())->translatedFormat('j F'),
            ],
            'topUp' => ['aiChats' => (int) $topUp['ai_chats'], 'price' => (int) $topUp['price']],
            'customFrom' => (int) config('businessos.billing.custom_from'),
            'sale' => $sale,
            'freeMonths' => 12 - (int) config('businessos.billing.yearly_months'),
            'selfServe' => (bool) config('businessos.billing.self_serve'),
        ]);
    }

    public function update(UpdatePlanRequest $request): RedirectResponse
    {
        $this->ensureSelfServe();
        $shop = $this->currentShop->get();
        $plan = Plan::from($request->validated('plan'));

        $shop->update(['settings' => [...($shop->settings ?? []), 'plan' => $plan->value, 'billing_period' => $request->validated('period')]]);

        Inertia::flash('success', __('You are on :plan now.', ['plan' => __($plan->label())]));

        return back();
    }

    /**
     * Adds a pack of extra AI chats. They never expire: the assistant uses them once the plan's chats for the month run out.
     */
    public function topUp(): RedirectResponse
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);
        $this->ensureSelfServe();

        $chats = (int) config('businessos.billing.top_up.ai_chats');
        $shop->update(['settings' => [...($shop->settings ?? []), 'ai_chat_credits' => $shop->aiChatCredits() + $chats]]);

        Inertia::flash('success', __(':count extra AI chats added. They do not expire.', ['count' => $chats]));

        return back();
    }

    /**
     * The sale behind the crossed-out prices: its name and last day. Null when no plan is on sale or it has ended.
     *
     * @return array{label: string, endsOn: string|null}|null
     */
    private function sale(): ?array
    {
        $endsOn = config('businessos.billing.sale.ends_on');
        $ended = $endsOn !== null && now()->startOfDay()->greaterThan(Carbon::parse($endsOn));
        $onSale = collect(Plan::cases())->contains(fn (Plan $plan): bool => $plan->regularPrice() !== null);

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
