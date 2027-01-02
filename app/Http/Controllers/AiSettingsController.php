<?php

namespace App\Http\Controllers;

use App\Enums\Plan;
use App\Models\ChannelConnection;
use App\Models\CommentTemplate;
use App\Models\Shop;
use App\Services\Ads\ShopAdvisor;
use App\Services\Assistant\AssistantAllowance;
use App\Services\Billing\SubscriptionBilling;
use App\Services\Comments\ReadyCommentTemplates;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The AI section: the assistant's switch and what is left of the plan's AI limits.
 */
class AiSettingsController extends Controller
{
    public function __construct(private CurrentShop $currentShop) {}

    public function show(AssistantAllowance $allowance, ShopAdvisor $advisor, SubscriptionBilling $billing): Response
    {
        $shop = $this->shop();

        return Inertia::render('Settings/Ai', [
            'aiReplies' => $shop->aiRepliesEnabled(),
            // Only online shops remind quiet buyers.
            'followUp' => $shop->isShop() ? $shop->followsUp() : null,
            'commentReplies' => $shop->isShop() ? $shop->commentReplies()['on'] : null,
            'hasConnections' => ChannelConnection::query()->exists(),
            // This month's AI replies: how many the assistant sent, out of the plan's allowance, and when it starts again.
            'aiUsage' => $allowance->usage($shop),
            'topUp' => $this->topUp($shop, $billing),
            'advice' => [
                'left' => $advisor->aiLeft($advisor->latest(), CarbonImmutable::now()),
                'limit' => $advisor->aiLimit(),
            ],
        ]);
    }

    /**
     * The owner's main switch for everything automatic: the assistant answering buyers and, in an online shop, comment
     * replies and the reminder to quiet buyers, which all go on or off with it. Each can still be changed on its own after.
     */
    public function assistant(Request $request, ReadyCommentTemplates $ready): RedirectResponse
    {
        $shop = $this->shop();
        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        // Comments are answered from the owner's replies: a shop that never opened that page gets the ready ones.
        if ($enabled && $shop->isShop() && ! isset($shop->settings['comment_replies']) && CommentTemplate::query()->doesntExist()) {
            $ready->addMissing($shop);
        }

        $settings = [...($shop->settings ?? []), 'ai_replies' => $enabled];

        if ($enabled) {
            $settings['ai_setup_done'] = true;
        }

        if ($shop->isShop()) {
            $comments = (array) ($settings['comment_replies'] ?? []);
            $settings['follow_up'] = $enabled;
            $settings['comment_replies'] = [
                ...$comments,
                'on' => $enabled,
                'ai' => $enabled,
                // Only comments written from now on are answered.
                ...($enabled && ! ($comments['on'] ?? false) ? ['since' => now()->toIso8601String()] : []),
            ];
        }

        $shop->update(['settings' => $settings]);
        Inertia::flash('success', match (true) {
            $enabled && $shop->isShop() => __('The assistant is on. It now answers new messages and comments, and reminds quiet buyers.'),
            $enabled => __('The assistant now answers new messages.'),
            $shop->isShop() => __('The assistant is off, with comment replies and reminders. Your team answers everything.'),
            default => __('The assistant is off. Your team answers every chat.'),
        });

        return back();
    }

    /**
     * The owner's switch for the one reminder to a buyer who went quiet.
     */
    public function followUp(Request $request): RedirectResponse
    {
        $shop = $this->shop();
        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $shop->update(['settings' => [...($shop->settings ?? []), 'follow_up' => $enabled]]);
        Inertia::flash('success', $enabled ? __('Buyers who go quiet now get one reminder.') : __('Reminders are off.'));

        return back();
    }

    private function shop(): Shop
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        return $shop;
    }

    /**
     * Extra AI replies come on top of a paid plan: not on the free trial.
     *
     * @return array{aiReplies: int, price: int, currency: string, selfServe: bool, viaFlitt: bool}|null
     */
    private function topUp(Shop $shop, SubscriptionBilling $billing): ?array
    {
        if ($shop->trial() !== null) {
            return null;
        }

        $pack = config('businessos.billing.top_up');
        $currency = SubscriptionBilling::currencyFor($shop);

        return [
            'aiReplies' => (int) $pack['ai_replies'],
            'price' => Plan::amountIn($pack['price'], $currency) ?? 0,
            'currency' => $currency->value,
            'selfServe' => $billing->isEnabled() || (bool) config('businessos.billing.self_serve'),
            'viaFlitt' => $billing->isEnabled(),
        ];
    }
}
