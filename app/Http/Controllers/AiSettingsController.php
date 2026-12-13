<?php

namespace App\Http\Controllers;

use App\Enums\Plan;
use App\Models\ChannelConnection;
use App\Models\Shop;
use App\Services\Ads\ShopAdvisor;
use App\Services\Assistant\AssistantAllowance;
use App\Services\Billing\SubscriptionBilling;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The AI section: the assistant's switch and first message, and what is left of the plan's AI limits.
 */
class AiSettingsController extends Controller
{
    public function __construct(private CurrentShop $currentShop) {}

    public function show(AssistantAllowance $allowance, ShopAdvisor $advisor, SubscriptionBilling $billing): Response
    {
        $shop = $this->shop();

        return Inertia::render('Settings/Ai', [
            'aiReplies' => $shop->aiRepliesEnabled(),
            // Lite has no AI replies: the switch gives way to a pointer to the plans.
            'aiInPlan' => $shop->aiAnswersInPlan(),
            'hasConnections' => ChannelConnection::query()->exists(),
            // This month's AI chats: how many the assistant took on, out of the plan's allowance, and when it starts again.
            'aiUsage' => $allowance->usage($shop),
            // The assistant's first message: the owner's own (null = not written), and the built-in one shown as the placeholder.
            'aiIntro' => $shop->assistantIntro(),
            'aiIntroDefault' => __($shop->isClinic()
                ? 'Hi! I am the automatic assistant of the clinic :shop. Write “operator” any time to talk to a person.'
                : 'Hi! I am the automatic assistant of :shop. Write “operator” any time to talk to a person.', ['shop' => $shop->name]),
            'topUp' => $this->topUp($shop, $billing),
            'advice' => [
                'left' => $advisor->aiLeft($advisor->latest(), CarbonImmutable::now()),
                'limit' => $advisor->aiLimit(),
            ],
        ]);
    }

    /**
     * The owner's switch for the AI assistant answering buyers in imported chats.
     */
    public function assistant(Request $request): RedirectResponse
    {
        $shop = $this->shop();
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        $settings = [...($shop->settings ?? []), 'ai_replies' => (bool) $enabled];

        if ($enabled) {
            $settings['ai_setup_done'] = true;
        }

        $shop->update(['settings' => $settings]);
        Inertia::flash('success', $enabled ? __('The assistant now answers new messages.') : __('The assistant is off. Your team answers every chat.'));

        return back();
    }

    /**
     * The assistant's first message to buyers. Empty puts the built-in introduction back.
     */
    public function intro(Request $request): RedirectResponse
    {
        $shop = $this->shop();
        $intro = trim((string) $request->validate(['intro' => ['nullable', 'string', 'max:600']])['intro']);

        $shop->update(['settings' => [...($shop->settings ?? []), 'ai_intro' => $intro !== '' ? $intro : null]]);
        Inertia::flash('success', $intro !== '' ? __('First message saved.') : __('The built-in first message is back.'));

        return back();
    }

    private function shop(): Shop
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        return $shop;
    }

    /**
     * Extra AI chats come on top of a paid plan with AI replies: not on the free trial, and not on Lite.
     *
     * @return array{aiChats: int, price: int, currency: string, selfServe: bool, viaFlitt: bool}|null
     */
    private function topUp(Shop $shop, SubscriptionBilling $billing): ?array
    {
        if ($shop->trial() !== null || ! $shop->aiAnswersInPlan()) {
            return null;
        }

        $pack = config('businessos.billing.top_up');
        $currency = SubscriptionBilling::currencyFor($shop);

        return [
            'aiChats' => (int) $pack['ai_chats'],
            'price' => Plan::amountIn($pack['price'], $currency) ?? 0,
            'currency' => $currency->value,
            'selfServe' => $billing->isEnabled() || (bool) config('businessos.billing.self_serve'),
            'viaFlitt' => $billing->isEnabled(),
        ];
    }
}
