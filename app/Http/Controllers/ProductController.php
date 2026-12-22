<?php

namespace App\Http\Controllers;

use App\Enums\ShopType;
use App\Http\Requests\Products\SaveProductRequest;
use App\Jobs\TranslateCatalog;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductImport;
use App\Models\ProductPhoto;
use App\Models\ProductVariant;
use App\Models\ShopifyStore;
use App\Models\StockRequest;
use App\Services\Catalog\CatalogTranslator;
use App\Services\Catalog\OptionLists;
use App\Services\Catalog\ProductCategories;
use App\Services\Catalog\ProductLimit;
use App\Services\Catalog\ProductService;
use App\Services\Catalog\StockRequests;
use App\Services\Website\ProductPhotos;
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
        $uncategorizedOnly = $request->string('category')->toString() === 'none';
        $canManageCategories = $request->user()?->can('create', Product::class) ?? false;
        $showCost = $this->canSeeCost($request);

        $products = $this->withStockFilter(Product::query()->search($search), $stockFilter)
            ->when($uncategorizedOnly, fn (Builder $query) => $query->uncategorized())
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
            'filters' => ['q' => $search, 'stock' => $stockFilter, 'category' => $uncategorizedOnly ? 'none' : null],
            // The stock tiles: all products, those with a size running low, those with a size sold out (within the search).
            'counts' => [
                'all' => Product::query()->search($search)->count(),
                'low' => $this->withStockFilter(Product::query()->search($search), 'low')->count(),
                'out' => $this->withStockFilter(Product::query()->search($search), 'out')->count(),
            ],
            // Products no category was found for: their tile, and the categories to give them right in the list.
            'uncategorized' => Product::query()->search($search)->uncategorized()->count(),
            'categoryNames' => $uncategorizedOnly && $canManageCategories ? $this->categorySuggestions() : [],
            'canAutoSort' => $canManageCategories && $this->currentShop->get()?->type() !== ShopType::Other,
            'total' => $products->total(),
            'lowThreshold' => (int) config('businessos.stock.low_threshold'),
            // "42 of 150 for sale" on plans with a product limit.
            'productLimit' => $this->productLimit(),
            'canImport' => $request->user()?->can('create', ProductImport::class) ?? false,
            'hasAnyProducts' => $search === '' && $stockFilter === null && ! $uncategorizedOnly ? $products->total() > 0 : Product::query()->exists(),
            // No categories yet: the page offers to make them (the owner decides when).
            'hasCategories' => Product::query()->whereNotNull('category')->where('category', '!=', '')->exists(),
            'canManageCategories' => $canManageCategories,
            // Products without an English name (the website's English version), and whether AI can fill them in.
            'missingEnglish' => Product::query()->where(fn (Builder $query) => $query->whereNull('name_en')->orWhere('name_en', ''))->count(),
            'canTranslate' => app(CatalogTranslator::class)->available() && ($request->user()?->can('create', Product::class) ?? false),
            // Buyers still waiting for a sold-out size, or back in stock and not told yet: the "Waiting for restock" list.
            'shopify' => $this->shopifyProps($request),
            'waitingCount' => ! Gate::allows('viewAny', Customer::class) ? 0 : StockRequest::query()->whereNull('told_at')
                ->where(fn (Builder $query) => $query->whereNull('wants_reminder')->orWhere('wants_reminder', true))
                ->count(),
        ]);
    }

    /**
     * @return array{used: int, limit: int}|null
     */
    private function productLimit(): ?array
    {
        $shop = $this->currentShop->get();
        $limit = $shop?->productLimit();

        return $limit === null ? null : ['used' => app(ProductLimit::class)->activeCount($shop), 'limit' => $limit];
    }

    /**
     * The "Sync with Shopify" button: only the owner sees it, and only when a store is connected.
     *
     * @return array{status: string, polledAt: string|null, progress: array{done: int, total: int|null}}|null
     */
    private function shopifyProps(Request $request): ?array
    {
        $store = ShopifyStore::query()->first();

        if ($store === null || ! ($request->user()?->can('update', $this->currentShop->get()) ?? false)) {
            return null;
        }

        return [
            'status' => $store->status,
            'polledAt' => $store->polled_at?->locale(app()->getLocale())->diffForHumans(),
            'progress' => ['done' => $store->import_done, 'total' => $store->import_total],
        ];
    }

    /**
     * Products on sale with a size/color that runs low (some left, at most the threshold) or is sold out.
     * Counted per size, not on the product's total: a sold-out M matters even when S is plentiful.
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    private function withStockFilter(Builder $query, ?string $filter): Builder
    {
        if ($filter === null) {
            return $query;
        }

        return $query
            ->where('is_active', true)
            ->whereHas('variants', fn (Builder $variants) => $filter === 'out'
                ? $variants->where('stock_qty', '<=', 0)
                : $variants->whereBetween('stock_qty', [1, (int) config('businessos.stock.low_threshold')]));
    }

    public function create(Request $request): Response
    {
        Gate::authorize('create', Product::class);

        return Inertia::render('Products/Edit', [
            'product' => null,
            'showCost' => $this->canSeeCost($request),
            'categories' => $this->categorySuggestions(),
            'optionLists' => $this->optionLists(),
            'canTranslate' => app(CatalogTranslator::class)->available(),
            'otherNames' => $this->otherNames(),
        ]);
    }

    /**
     * The ready sizes and colors (volumes, materials…) of this shop, for picking instead of typing.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function optionLists(): ?array
    {
        $shop = $this->currentShop->get();

        return $shop !== null ? (new OptionLists($shop))->toArray() : null;
    }

    public function store(SaveProductRequest $request, ProductService $products): RedirectResponse
    {
        $product = $products->save(
            new Product,
            $request->productAttributes($this->canSeeCost($request)),
            $request->variants(),
            $request->uploadedImage(),
        );
        $products->syncPhotos($product, $request->uploadedPhotos());

        $this->translateIfMissing($product);
        Inertia::flash('success', __(':name added.', ['name' => $product->name]));

        return redirect()->route('products.index');
    }

    public function edit(Request $request, Product $product, StockRequests $stockRequests): Response
    {
        Gate::authorize('update', $product);

        $product->load('variants', 'photos');
        $showCost = $this->canSeeCost($request);

        return Inertia::render('Products/Edit', [
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'nameEn' => $product->name_en,
                // The translator named it in Georgian (from nameEn) and the owner has not renamed it since.
                'nameTranslated' => $product->name_translated_at !== null,
                'description' => $product->description,
                'aiNotes' => $product->ai_notes,
                'category' => $product->category,
                'sku' => $product->sku,
                'weightKg' => $product->weight_kg === null ? null : rtrim(rtrim($product->weight_kg, '0'), '.'),
                'sellPrice' => Money::toInput($product->sell_price),
                'costPrice' => $showCost ? Money::toInput($product->cost_price) : null,
                'isActive' => $product->is_active,
                'imageUrl' => ProductService::imageUrl($product),
                'imageDownloadUrl' => ProductService::imageUrl($product, download: true),
                'photos' => $product->photos->map(fn (ProductPhoto $photo): array => ['id' => $photo->id, 'url' => ProductService::photoUrl($photo, thumb: true)])->all(),
                'variants' => $product->variants->map(fn (ProductVariant $variant): array => [
                    'id' => $variant->id,
                    'size' => $variant->size ?? '',
                    'color' => $variant->color ?? '',
                    'stockQty' => $variant->stock_qty,
                ])->all(),
            ],
            'showCost' => $showCost,
            'categories' => $this->categorySuggestions(),
            'optionLists' => $this->optionLists(),
            'canTranslate' => app(CatalogTranslator::class)->available(),
            'canDelete' => $request->user()?->can('delete', $product) ?? false,
            'otherNames' => $this->otherNames($product),
            // Buyers who asked for a sold-out size of it, from still waiting to told it is back (see StockRequests::present).
            'waiting' => ! Gate::allows('viewAny', Customer::class) ? [] : $stockRequests->present(StockRequest::query()
                ->where('product_id', $product->id)
                ->with(StockRequests::presentWith())
                ->latest()
                ->get()),
        ]);
    }

    public function update(SaveProductRequest $request, Product $product, ProductService $products): RedirectResponse
    {
        $originalName = $product->name;

        $products->save(
            $product,
            $request->productAttributes($this->canSeeCost($request)),
            $request->variants(),
            $request->uploadedImage(),
            $request->boolean('remove_image'),
        );
        $products->syncPhotos($product, $request->uploadedPhotos(), $request->removedPhotoIds());
        $this->keepOwnersName($product, $originalName);
        $this->translateIfMissing($product);

        Inertia::flash('success', __('Saved.'));

        return redirect()->route('products.index');
    }

    /**
     * The owner renamed a product the translator had named in Georgian: the name is theirs now, so the
     * "we named it in Georgian" notice goes away.
     */
    private function keepOwnersName(Product $product, string $originalName): void
    {
        if ($product->name_translated_at !== null && $product->name !== $originalName) {
            $product->forceFill(['name_translated_at' => null])->saveQuietly();
        }
    }

    /**
     * Other products of the shop, so the form can warn when the typed name is already taken.
     *
     * @return list<array{id: int, name: string, nameEn: string|null}>
     */
    private function otherNames(?Product $except = null): array
    {
        return Product::query()
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except->id))
            ->orderByDesc('id')
            ->limit(2000)
            ->get(['id', 'name', 'name_en'])
            ->map(fn (Product $product): array => ['id' => $product->id, 'name' => $product->name, 'nameEn' => $product->name_en])
            ->all();
    }

    /**
     * A product saved without an English name gets one in the background (when translation is set up).
     */
    private function translateIfMissing(Product $product): void
    {
        if (blank($product->name_en) && app(CatalogTranslator::class)->available()) {
            TranslateCatalog::dispatch($product->shop_id);
        }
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
    public function image(Request $request, Product $product, ProductPhotos $photos): StreamedResponse
    {
        Gate::authorize('view', $product);

        abort_if($product->image_path === null, 404);

        // "Download photo" (post kit) saves it as a file named after the product, to post it on Instagram or Facebook.
        $download = $request->boolean('download');
        $name = $download ? (Str::slug($product->name) ?: 'product').'.'.pathinfo($product->image_path, PATHINFO_EXTENSION) : null;

        // A photo GD cannot read is sent as it was uploaded.
        $path = ! $download && $request->integer('w') === ProductService::THUMB_WIDTH
            ? ($photos->resized($product->image_path, ProductService::THUMB_WIDTH) ?? $product->image_path)
            : $product->image_path;

        return Storage::disk(config('filesystems.default'))->response($path, $name, [
            'Cache-Control' => 'private, max-age=1800',
        ], $download ? 'attachment' : 'inline');
    }

    /**
     * Streams one of the product's extra photos. Reached only through a short-lived signed link.
     */
    public function photo(Request $request, Product $product, ProductPhoto $photo, ProductPhotos $photos): StreamedResponse
    {
        Gate::authorize('view', $product);

        abort_unless($photo->product_id === $product->id, 404);

        $path = $request->integer('w') === ProductService::THUMB_WIDTH
            ? ($photos->resized($photo->path, ProductService::THUMB_WIDTH) ?? $photo->path)
            : $photo->path;

        return Storage::disk(config('filesystems.default'))->response($path, null, ['Cache-Control' => 'private, max-age=1800']);
    }

    /**
     * Categories to pick from in one tap: the ones the shop already uses (most used first), then suggestions for its kind of shop.
     *
     * @return list<string>
     */
    private function categorySuggestions(): array
    {
        $used = Product::query()->whereNotNull('category')->where('category', '!=', '')->selectRaw('category, count(*) as uses')->groupBy('category')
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
            'nameEn' => $product->name_en,
            'nameTranslated' => $product->name_translated_at !== null,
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
            'imageUrl' => ProductService::thumbUrl($product),
            'isActive' => $product->is_active,
        ];
    }
}
