<?php

namespace App\Http\Controllers;

use App\Enums\ShopType;
use App\Http\Requests\Products\SaveProductRequest;
use App\Models\Product;
use App\Models\ProductImport;
use App\Models\ProductVariant;
use App\Models\StockRequest;
use App\Services\Catalog\ProductCategories;
use App\Services\Catalog\ProductService;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductController extends Controller
{
    private const STOCK_FILTERS = ['low', 'out'];

    public function __construct(private CurrentShop $currentShop) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Product::class);

        $search = trim($request->string('q')->toString());
        $stockFilter = in_array($request->string('stock')->toString(), self::STOCK_FILTERS, true) ? $request->string('stock')->toString() : null;
        $showCost = $this->canSeeCost($request);

        $products = $this->withStockFilter(Product::query()->search($search), $stockFilter)
            ->with('variants:id,product_id,size,color,stock_qty')
            ->withSum('variants', 'stock_qty')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(24)
            ->withQueryString()
            ->through(fn (Product $product): array => $this->listItem($product, $showCost));

        return Inertia::render('Products/Index', [
            'products' => Inertia::scroll($products),
            'filters' => ['q' => $search, 'stock' => $stockFilter],
            // The stock tiles: products on sale, how many run low, how many are gone (within the search).
            'counts' => [
                'all' => Product::query()->search($search)->count(),
                'low' => $this->withStockFilter(Product::query()->search($search), 'low')->count(),
                'out' => $this->withStockFilter(Product::query()->search($search), 'out')->count(),
            ],
            'total' => $products->total(),
            'lowThreshold' => (int) config('businessos.stock.low_threshold'),
            'canImport' => $request->user()?->can('create', ProductImport::class) ?? false,
            'hasAnyProducts' => $search === '' && $stockFilter === null ? $products->total() > 0 : Product::query()->exists(),
            // No categories yet: the page offers to make them (the owner decides when).
            'hasCategories' => Product::query()->whereNotNull('category')->where('category', '!=', '')->exists(),
            'canManageCategories' => $request->user()?->can('create', Product::class) ?? false,
        ]);
    }

    /**
     * Products on sale that run low (some left, at most the threshold) or are gone (nothing left).
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    private function withStockFilter(Builder $query, ?string $filter): Builder
    {
        if ($filter === null) {
            return $query;
        }

        $stock = '(select coalesce(sum(stock_qty), 0) from product_variants where product_variants.product_id = products.id)';

        return $query
            ->where('is_active', true)
            ->when($filter === 'low', fn (Builder $query) => $query->whereRaw("{$stock} between 1 and ?", [(int) config('businessos.stock.low_threshold')]))
            ->when($filter === 'out', fn (Builder $query) => $query->whereRaw("{$stock} = 0"));
    }

    public function create(Request $request): Response
    {
        Gate::authorize('create', Product::class);

        return Inertia::render('Products/Edit', [
            'product' => null,
            'showCost' => $this->canSeeCost($request),
            'categories' => $this->categorySuggestions(),
        ]);
    }

    public function store(SaveProductRequest $request, ProductService $products): RedirectResponse
    {
        $product = $products->save(
            new Product,
            $request->productAttributes($this->canSeeCost($request)),
            $request->variants(),
            $request->uploadedImage(),
        );

        Inertia::flash('success', __(':name added.', ['name' => $product->name]));

        return redirect()->route('products.index');
    }

    public function edit(Request $request, Product $product): Response
    {
        Gate::authorize('update', $product);

        $product->load('variants');
        $showCost = $this->canSeeCost($request);

        return Inertia::render('Products/Edit', [
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'category' => $product->category,
                'sku' => $product->sku,
                'sellPrice' => Money::toInput($product->sell_price),
                'costPrice' => $showCost ? Money::toInput($product->cost_price) : null,
                'isActive' => $product->is_active,
                'imageUrl' => ProductService::imageUrl($product),
                'imageDownloadUrl' => ProductService::imageUrl($product, download: true),
                'variants' => $product->variants->map(fn (ProductVariant $variant): array => [
                    'id' => $variant->id,
                    'size' => $variant->size ?? '',
                    'color' => $variant->color ?? '',
                    'stockQty' => $variant->stock_qty,
                ])->all(),
            ],
            'showCost' => $showCost,
            'categories' => $this->categorySuggestions(),
            'canDelete' => $request->user()?->can('delete', $product) ?? false,
            // Buyers who asked for a sold-out size of it: still waiting, or told it is back (the team writes to them).
            'waiting' => StockRequest::query()
                ->where('product_id', $product->id)
                ->with(['variant', 'conversation:id,buyer_name,channel', 'customer:id,name'])
                ->latest()
                ->get()
                ->map(fn (StockRequest $waiting): array => [
                    'id' => $waiting->id,
                    'buyer' => $waiting->customer->name ?? $waiting->conversation->buyer_name ?? __('Buyer'),
                    'channel' => $waiting->conversation?->channel->value,
                    'variant' => implode(' · ', array_filter([$waiting->variant?->size, $waiting->variant?->color])),
                    'askedAt' => $waiting->created_at->locale(app()->getLocale())->diffForHumans(),
                    'back' => $waiting->restocked_at !== null,
                    'chatUrl' => route('inbox.show', $waiting->chat_conversation_id),
                ])
                ->all(),
        ]);
    }

    public function update(SaveProductRequest $request, Product $product, ProductService $products): RedirectResponse
    {
        $products->save(
            $product,
            $request->productAttributes($this->canSeeCost($request)),
            $request->variants(),
            $request->uploadedImage(),
            $request->boolean('remove_image'),
        );

        Inertia::flash('success', __('Saved.'));

        return redirect()->route('products.index');
    }

    public function destroy(Product $product, ProductService $products): RedirectResponse
    {
        Gate::authorize('delete', $product);

        $products->delete($product);

        Inertia::flash('success', __(':name deleted.', ['name' => $product->name]));

        return redirect()->route('products.index');
    }

    /**
     * Streams the private product image. Reached only through a short-lived signed link.
     */
    public function image(Request $request, Product $product): StreamedResponse
    {
        Gate::authorize('view', $product);

        abort_if($product->image_path === null, 404);

        // "Download photo" (post kit) saves it as a file named after the product, to post it on Instagram or Facebook.
        $download = $request->boolean('download');
        $name = $download ? (Str::slug($product->name) ?: 'product').'.'.pathinfo($product->image_path, PATHINFO_EXTENSION) : null;

        return Storage::disk(config('filesystems.default'))->response($product->image_path, $name, [
            'Cache-Control' => 'private, max-age=1800',
        ], $download ? 'attachment' : 'inline');
    }

    /**
     * Categories to pick from in one tap: the ones the shop already uses (most used first), then suggestions for its kind of shop.
     *
     * @return list<string>
     */
    private function categorySuggestions(): array
    {
        $used = Product::query()->whereNotNull('category')->selectRaw('category, count(*) as uses')->groupBy('category')
            ->orderByDesc('uses')->limit(30)->pluck('category')->map(fn (mixed $name): string => (string) $name);
        $type = $this->currentShop->get()?->type() ?? ShopType::Other;
        $suggested = collect(app(ProductCategories::class)->suggestions($type))->map(fn (string $key): string => __($key));

        return $used->merge($suggested)->unique(fn (string $name): string => mb_strtolower($name))->values()->all();
    }

    private function canSeeCost(Request $request): bool
    {
        $shop = $this->currentShop->get();

        return $shop !== null && ($request->user()?->can('viewFinancials', $shop) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    private function listItem(Product $product, bool $showCost): array
    {
        $sizes = $product->variants->pluck('size')->filter()->unique()->values();
        $colors = $product->variants->pluck('color')->filter()->unique()->values();
        $stock = (int) $product->variants_sum_stock_qty;

        return [
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'category' => filled($product->category) ? $product->category : null,
            'sellPrice' => $product->sell_price,
            'costPrice' => $showCost ? $product->cost_price : null,
            'stock' => $stock,
            'lowStock' => $product->is_active && $stock <= (int) config('businessos.stock.low_threshold'),
            'sizes' => $sizes->take(6)->all(),
            // Each size/color with what is left of it, for the stock chips in the list.
            'variants' => $product->variants->map(fn (ProductVariant $variant): array => [
                'id' => $variant->id,
                'label' => implode(' · ', array_filter([$variant->size, $variant->color])),
                'stock' => $variant->stock_qty,
            ])->values()->all(),
            'colorCount' => $colors->count(),
            'imageUrl' => ProductService::imageUrl($product),
            'isActive' => $product->is_active,
        ];
    }
}
