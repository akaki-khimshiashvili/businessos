<?php

namespace App\Http\Controllers;

use App\Http\Requests\Products\SaveProductRequest;
use App\Models\Product;
use App\Models\ProductImport;
use App\Models\ProductVariant;
use App\Services\Catalog\ProductService;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductController extends Controller
{
    /**
     * Stock at or below this counts as running low.
     */
    private const LOW_STOCK = 3;

    public function __construct(private CurrentShop $currentShop) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Product::class);

        $search = trim($request->string('q')->toString());
        $showCost = $this->canSeeCost($request);

        $products = Product::query()
            ->search($search)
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
            'filters' => ['q' => $search],
            'canImport' => $request->user()?->can('create', ProductImport::class) ?? false,
            'hasAnyProducts' => $search === '' ? $products->total() > 0 : Product::query()->exists(),
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('create', Product::class);

        return Inertia::render('Products/Edit', [
            'product' => null,
            'showCost' => $this->canSeeCost($request),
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
                'sku' => $product->sku,
                'sellPrice' => Money::toInput($product->sell_price),
                'costPrice' => $showCost ? Money::toInput($product->cost_price) : null,
                'isActive' => $product->is_active,
                'imageUrl' => ProductService::imageUrl($product),
                'variants' => $product->variants->map(fn (ProductVariant $variant): array => [
                    'id' => $variant->id,
                    'size' => $variant->size ?? '',
                    'color' => $variant->color ?? '',
                    'stockQty' => $variant->stock_qty,
                ])->all(),
            ],
            'showCost' => $showCost,
            'canDelete' => $request->user()?->can('delete', $product) ?? false,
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
    public function image(Product $product): StreamedResponse
    {
        Gate::authorize('view', $product);

        abort_if($product->image_path === null, 404);

        return Storage::disk(config('filesystems.default'))->response($product->image_path, null, [
            'Cache-Control' => 'private, max-age=1800',
        ]);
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
            'sellPrice' => $product->sell_price,
            'costPrice' => $showCost ? $product->cost_price : null,
            'stock' => $stock,
            'lowStock' => $product->is_active && $stock <= self::LOW_STOCK,
            'sizes' => $sizes->take(6)->all(),
            'colorCount' => $colors->count(),
            'imageUrl' => ProductService::imageUrl($product),
            'isActive' => $product->is_active,
        ];
    }
}
