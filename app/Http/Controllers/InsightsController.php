<?php

namespace App\Http\Controllers;

use App\Enums\MarketingGoal;
use App\Jobs\TranslateShopAdvice;
use App\Models\AdAccount;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ShopAdvice;
use App\Services\Ads\AdviceTranslator;
use App\Services\Ads\GoalPlanner;
use App\Services\Ads\MetaAdsClient;
use App\Services\Ads\ShopAdvisor;
use App\Services\Ads\ShopTips;
use App\Services\Reports\AdInsights;
use App\Services\Reports\CustomerInsights;
use App\Services\Reports\ProductInsights;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Insights: how products perform and how buyers behave. Everyone in the shop can open it; money (revenue, profit,
 * margins, stock value) is only shown to those who may see the shop's finances.
 */
class InsightsController extends Controller
{
    public function products(Request $request, CurrentShop $currentShop, ProductInsights $insights): Response
    {
        Gate::authorize('viewAny', Product::class);
        $shop = $currentShop->get();

        return Inertia::render('Products/Analytics', [
            'products' => $insights->build($shop, $this->days($request), $this->withMoney($request), CarbonImmutable::now()),
        ]);
    }

    public function customers(Request $request, CurrentShop $currentShop, CustomerInsights $insights): Response
    {
        Gate::authorize('viewAny', Customer::class);

        return Inertia::render('Customers/Analytics', [
            'customers' => $insights->overview($this->days($request), $this->withMoney($request), CarbonImmutable::now()),
        ]);
    }

    /**
     * The shop's Meta ads, ranked by what they brought, and the AI's advice on what to do next. Owners only (money).
     */
    public function ads(Request $request, CurrentShop $currentShop, AdInsights $insights, ShopAdvisor $advisor, AdviceTranslator $translator, MetaAdsClient $meta): Response
    {
        $shop = $currentShop->get();
        Gate::authorize('manageAds', $shop);

        $now = CarbonImmutable::now();
        $days = $request->integer('days', AdInsights::RANGES[1]);
        $days = in_array($days, AdInsights::RANGES, true) ? $days : AdInsights::RANGES[1];
        $account = AdAccount::query()->first();
        // The advice is written from profit and margins, so it is money: only for people who may see the shop's finances.
        $adviceVisible = $request->user()?->can('viewFinancials', $shop) ?? false;
        $advice = $adviceVisible ? $advisor->latest() : null;
        $pending = $request->session()->get('ads.pending');

        return Inertia::render('Marketing/Ads', [
            'ads' => [
                'configured' => $meta->isConfigured(),
                'report' => $account !== null ? $insights->build($shop, $account, $days, $now) : null,
                'tips' => app(ShopTips::class)->for($shop, $now),
                'plan' => app(GoalPlanner::class)->for($shop, $now, app()->getLocale()),
                'ranges' => AdInsights::RANGES,
                'days' => $days,
                'adviceHidden' => ! $adviceVisible,
                'choose' => is_array($pending) && $pending['shop'] === $shop?->id ? $pending['accounts'] : null,
                'advisorSettings' => $adviceVisible ? [...$shop->marketingSettings(), 'goals' => MarketingGoal::values()] : null,
                'advice' => $advice !== null ? $this->adviceProps($advice, $advisor, $translator, $now) : null,
            ],
        ]);
    }

    /**
     * The advice for the page, in the page's language: actions with product links, what worked and did not, campaigns
     * and the week of posts. Advice not yet in this language is shown as written while it is translated in the background.
     *
     * @return array<string, mixed>
     */
    private function adviceProps(ShopAdvice $advice, ShopAdvisor $advisor, AdviceTranslator $translator, CarbonImmutable $now): array
    {
        $locale = app()->getLocale();
        $content = $advice->inLocale($locale);
        $translating = false;

        if ($content === null) {
            $translating = $translator->mayTry($advice, $locale);

            if ($translating) {
                TranslateShopAdvice::dispatch($advice->shop_id, $locale);
            }

            $content = $advice->inLocale($advice->locale);
            $locale = $advice->locale;
        }

        $report = $content['report'] ?? [];
        $campaigns = collect($report['campaigns'] ?? []);
        $plan = collect($report['contentPlan'] ?? []);
        $ids = $campaigns->pluck('productIds')->flatten()->merge($plan->pluck('productId'))->filter()->unique()->values();
        $products = Product::query()->whereIn('id', $ids)->get(['id', 'name'])->keyBy('id');
        $link = fn (mixed $id): ?array => $products->has($id) ? ['id' => $products[$id]->id, 'name' => $products[$id]->name, 'url' => route('products.edit', $id)] : null;

        return [
            'summary' => $content['summary'],
            'locale' => $locale,
            'translating' => $translating,
            'items' => collect($content['items'])->map(fn (array $item): array => [
                ...$item,
                'steps' => $item['steps'] ?? [],
                'impact' => $item['impact'] ?? null,
                'productUrl' => ($item['productId'] ?? null) !== null ? route('products.edit', $item['productId']) : null,
            ])->all(),
            'worked' => $report['worked'] ?? [],
            'notWorking' => $report['notWorking'] ?? [],
            'campaigns' => $campaigns->map(function (array $campaign) use ($link): array {
                $productIds = $campaign['productIds'] ?? [];
                unset($campaign['productIds']);

                return [
                    ...$campaign,
                    'products' => collect($productIds)->map($link)->filter()->values()->all(),
                    'totalBudget' => (int) $campaign['dailyBudget'] * (int) $campaign['days'],
                ];
            })->all(),
            'contentPlan' => $plan->map(function (array $post) use ($link): array {
                $productId = $post['productId'] ?? null;
                unset($post['productId']);

                return [...$post, 'product' => $productId !== null ? $link($productId) : null];
            })->all(),
            'source' => $advice->source,
            'generatedAt' => $advice->generated_at->toIso8601String(),
            'canRefresh' => $advisor->canRefresh($advice, $now),
            'left' => $advisor->aiLeft($advice, $now),
            'limit' => $advisor->aiLimit(),
        ];
    }

    private function days(Request $request): int
    {
        $days = $request->integer('days', ProductInsights::RANGES[0]);

        return in_array($days, ProductInsights::RANGES, true) ? $days : ProductInsights::RANGES[0];
    }

    private function withMoney(Request $request): bool
    {
        $shop = app(CurrentShop::class)->get();

        return $shop !== null && ($request->user()?->can('viewFinancials', $shop) ?? false);
    }
}
