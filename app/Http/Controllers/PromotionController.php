<?php

namespace App\Http\Controllers;

use App\Enums\PromotionType;
use App\Http\Requests\Sales\SavePromotionRequest;
use App\Models\Product;
use App\Models\Promotion;
use App\Services\Catalog\ProductService;
use App\Services\Catalog\PromotionDrafter;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Sales: price cuts, 1+1 and other multi-buy deals, order discounts, free delivery and gifts. The AI assistant and
 * every order total follow the sales that are running (see PromotionPricer). The owner can also describe a sale in
 * their own words and get the form filled in (PromotionDrafter).
 */
class PromotionController extends Controller
{
    /** Order of the piles on the list. */
    private const STATES = ['running', 'scheduled', 'paused', 'ended'];

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Promotion::class);

        $promotions = Promotion::query()->with('products:id,name')->latest('id')->get()
            ->sortBy(fn (Promotion $promotion): int => (int) array_search($promotion->state(), self::STATES, true))
            ->values();

        return Inertia::render('Sales/Index', [
            'promotions' => $promotions->map(fn (Promotion $promotion): array => $this->listItem($promotion))->all(),
            'counts' => array_merge(array_fill_keys(self::STATES, 0), $promotions->countBy(fn (Promotion $promotion): string => $promotion->state())->all()),
            'canManage' => $request->user()?->can('create', Promotion::class) ?? false,
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('create', Promotion::class);

        /** @var array{draft: array<string, mixed>, understood: bool, summary: string|null, unmatched: list<string>, byAi: bool, text: string, key: string}|null $ai */
        $ai = $request->session()->get('promotion_draft');

        return Inertia::render('Sales/Edit', [
            'promotion' => $ai['draft'] ?? $this->blank($request->integer('product')),
            'promotionId' => null,
            'products' => $this->catalog(),
            'ai' => $ai === null ? null : ['key' => $ai['key'], 'text' => $ai['text'], 'understood' => $ai['understood'], 'summary' => $ai['summary'], 'unmatched' => $ai['unmatched'], 'byAi' => $ai['byAi']],
        ]);
    }

    /**
     * The owner describes a sale in their own words: the form comes back filled in, to check and save.
     */
    public function draft(Request $request, PromotionDrafter $drafter): RedirectResponse
    {
        Gate::authorize('create', Promotion::class);
        $text = trim((string) $request->validate(['text' => ['required', 'string', 'min:3', 'max:1000']])['text']);

        $request->session()->flash('promotion_draft', [...$drafter->draft($text), 'text' => $text, 'key' => Str::random(10)]);

        return redirect()->route('sales.create');
    }

    public function store(SavePromotionRequest $request): RedirectResponse
    {
        $promotion = Promotion::create($request->promotionAttributes());
        $promotion->products()->sync($request->productIds());

        Inertia::flash('success', __('“:name” saved. The AI assistant now quotes these prices.', ['name' => $promotion->name]));

        return redirect()->route('sales.index');
    }

    public function edit(Promotion $promotion): Response
    {
        Gate::authorize('update', $promotion);

        $promotion->load('products:id');
        $settings = $promotion->settings;
        $money = fn (string $key): string => isset($settings[$key]) ? Money::toInput((int) $settings[$key]) : '';

        return Inertia::render('Sales/Edit', [
            'promotion' => [
                'name' => $promotion->name,
                'type' => $promotion->type->value,
                'percent' => (string) ($settings['percent'] ?? ''),
                'amount' => $money('amount'),
                'price' => $money('price'),
                'buy' => (string) ($settings['buy'] ?? '1'),
                'get' => (string) ($settings['get'] ?? '1'),
                'get_mode' => isset($settings['get_price']) ? 'price' : 'percent',
                'get_percent' => (string) ($settings['get_percent'] ?? '100'),
                'get_price' => $money('get_price'),
                'discount_on' => $settings['discount_on'] ?? 'cheapest',
                'quantity' => (string) ($settings['quantity'] ?? '2'),
                'min_total' => $money('min_total'),
                'gift_product_id' => $settings['gift_product_id'] ?? null,
                'all_products' => $promotion->all_products,
                'product_ids' => $promotion->products->pluck('id')->all(),
                'starts_on' => $promotion->starts_on?->toDateString() ?? '',
                'ends_on' => $promotion->ends_on?->toDateString() ?? '',
                'is_active' => $promotion->is_active,
                'note' => $promotion->note ?? '',
            ],
            'promotionId' => $promotion->id,
            'products' => $this->catalog(),
            'ai' => null,
        ]);
    }

    public function update(SavePromotionRequest $request, Promotion $promotion): RedirectResponse
    {
        $promotion->update($request->promotionAttributes());
        $promotion->products()->sync($request->productIds());

        Inertia::flash('success', __('“:name” saved. The AI assistant now quotes these prices.', ['name' => $promotion->name]));

        return redirect()->route('sales.index');
    }

    /**
     * Pause or restart a sale from the list.
     */
    public function toggle(Promotion $promotion): RedirectResponse
    {
        Gate::authorize('update', $promotion);

        $promotion->update(['is_active' => ! $promotion->is_active]);

        Inertia::flash('success', $promotion->is_active ? __('“:name” is on again.', ['name' => $promotion->name]) : __('“:name” is paused.', ['name' => $promotion->name]));

        return back();
    }

    public function destroy(Promotion $promotion): RedirectResponse
    {
        Gate::authorize('delete', $promotion);

        $promotion->delete();

        Inertia::flash('success', __('Sale deleted.'));

        return redirect()->route('sales.index');
    }

    /**
     * @return array<string, mixed>
     */
    private function listItem(Promotion $promotion): array
    {
        $locale = app()->getLocale();

        return [
            'id' => $promotion->id,
            'name' => $promotion->name,
            'type' => $promotion->type->value,
            'typeLabel' => __($promotion->type->label()),
            'rule' => $this->ruleLabel($promotion),
            'state' => $promotion->state(),
            'startsOn' => $promotion->starts_on?->locale($locale)->translatedFormat('j F'),
            'endsOn' => $promotion->ends_on?->locale($locale)->translatedFormat('j F'),
            'daysLeft' => $promotion->ends_on !== null && $promotion->state() === 'running' ? (int) now()->startOfDay()->diffInDays($promotion->ends_on) : null,
            'allProducts' => $promotion->all_products,
            'productCount' => $promotion->products->count(),
            'productNames' => $promotion->products->take(3)->pluck('name')->all(),
            'note' => $promotion->note,
        ];
    }

    /**
     * The sale's headline in the viewer's language: "−20%", "1+1", "3 for 100", "Free delivery from 150".
     */
    private function ruleLabel(Promotion $promotion): string
    {
        $money = fn (?int $tetri): string => Money::format((int) $tetri, app()->getLocale());
        $from = $promotion->setting('min_total') ? ' '.__('from :amount', ['amount' => $money($promotion->setting('min_total'))]) : '';

        return match ($promotion->type) {
            PromotionType::Percent => '−'.$promotion->setting('percent').'%',
            PromotionType::AmountOff => '−'.$money($promotion->setting('amount')),
            PromotionType::FixedPrice => __('Each :price', ['price' => $money($promotion->setting('price'))]),
            PromotionType::BuyGet => $promotion->setting('get_price') !== null
                ? __('Buy :buy, get :get for :price', ['buy' => $promotion->setting('buy'), 'get' => $promotion->setting('get'), 'price' => $money($promotion->setting('get_price'))])
                : ($promotion->setting('get_percent') >= 100
                ? $promotion->setting('buy').'+'.$promotion->setting('get')
                : __('Buy :buy, get :get at −:percent%', ['buy' => $promotion->setting('buy'), 'get' => $promotion->setting('get'), 'percent' => $promotion->setting('get_percent')])),
            PromotionType::Bundle => __(':count for :price', ['count' => $promotion->setting('quantity'), 'price' => $money($promotion->setting('price'))]),
            PromotionType::OrderDiscount => ($promotion->setting('percent') ? '−'.$promotion->setting('percent').'%' : '−'.$money($promotion->setting('amount'))).$from,
            PromotionType::FreeDelivery => __('Free delivery').$from,
            PromotionType::Gift => __('Gift: :name', ['name' => Product::query()->find($promotion->setting('gift_product_id'))->name ?? '—']).$from,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function blank(int $productId = 0): array
    {
        // A link from the tips starts the sale with its product already picked.
        $productIds = $productId > 0 && Product::query()->whereKey($productId)->exists() ? [$productId] : [];

        return [
            'name' => '', 'type' => PromotionType::Percent->value, 'percent' => '', 'amount' => '', 'price' => '', 'buy' => '1', 'get' => '1',
            'get_mode' => 'percent', 'get_percent' => '100', 'get_price' => '', 'discount_on' => 'cheapest', 'quantity' => '2', 'min_total' => '', 'gift_product_id' => null, 'all_products' => false, 'product_ids' => $productIds,
            'starts_on' => '', 'ends_on' => '', 'is_active' => true, 'note' => '',
        ];
    }

    /**
     * The products to pick from (on sale or not, so the owner can prepare a sale for an item they will restock).
     *
     * @return list<array{id: int, name: string, price: int, imageUrl: string|null, isActive: bool}>
     */
    private function catalog(): array
    {
        return Product::query()->orderByDesc('is_active')->orderBy('name')->limit(1000)->get(['id', 'name', 'sell_price', 'image_path', 'is_active'])
            ->map(fn (Product $product): array => [
                'id' => $product->id,
                'name' => $product->name,
                'price' => $product->sell_price,
                'imageUrl' => ProductService::imageUrl($product),
                'isActive' => $product->is_active,
            ])->values()->all();
    }
}
