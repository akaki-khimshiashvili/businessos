<?php

namespace App\Http\Controllers;

use App\Enums\ShopType;
use App\Http\Requests\Products\SaveProductCategoryRequest;
use App\Models\Product;
use App\Services\Catalog\CatalogTranslator;
use App\Services\Catalog\ProductCategories;
use App\Services\Catalog\ProductService;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Categories page (from Products): the shelves the shop's website groups products on. The owner sorts products
 * into them automatically when they want to, and makes, renames, orders and removes them by hand.
 *
 * A category is the text on its products (products.category); its place in the order is kept on the shop.
 */
class ProductCategoryController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private ProductCategories $categories) {}

    public function index(): Response
    {
        Gate::authorize('create', Product::class);

        $shop = $this->currentShop->get();
        $counts = Product::query()->whereNotNull('category')->where('category', '!=', '')
            ->selectRaw('category, count(*) as products')->groupBy('category')->pluck('products', 'category')
            ->map(fn (mixed $count): int => (int) $count)->all();

        $arranged = $this->categories->arrange($shop, $counts);
        $english = $this->categories->englishNames($shop, array_column($arranged, 'name'));

        return Inertia::render('Products/Categories', [
            'categories' => array_map(fn (array $category): array => [...$category, 'nameEn' => $english[$category['name']] ?? null], $arranged),
            'canTranslate' => app(CatalogTranslator::class)->available(),
            'products' => Product::query()->orderByDesc('is_active')->orderBy('name')->get(['id', 'name', 'category', 'image_path', 'is_active'])
                ->map(fn (Product $product): array => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'category' => filled($product->category) ? $product->category : null,
                    'imageUrl' => ProductService::imageUrl($product),
                    'isActive' => $product->is_active,
                ])->all(),
            // Automatic sorting knows the words of each kind of shop; a shop of "other" things has none to go by.
            'canAutoSort' => $shop->type() !== ShopType::Other,
            'suggestions' => array_map(fn (string $key): string => __($key), $this->categories->suggestions($shop->type())),
        ]);
    }

    /**
     * Gives every product without a category one guessed from its name.
     */
    public function sort(): RedirectResponse
    {
        Gate::authorize('create', Product::class);

        $sorted = $this->categories->sortUncategorized($this->currentShop->get());

        Inertia::flash('success', $sorted > 0
            ? trans_choice('{1} 1 product sorted into a category.|[2,*] :count products sorted into categories.', $sorted, ['count' => $sorted])
            : __('No product name pointed to a category. Make one and pick its products.'));

        return back();
    }

    public function store(SaveProductCategoryRequest $request): RedirectResponse
    {
        $name = $request->validated('name');
        $shop = $this->currentShop->get();

        Product::query()->whereKey($request->productIds())->update(['category' => $name]);
        $this->categories->saveOrder($shop, [...$this->categories->ownOrder($shop), $name]);
        $this->categories->saveEnglishNames($shop, [$name => $request->validated('name_en')]);

        Inertia::flash('success', __('Category “:name” made.', ['name' => $name]));

        return back();
    }

    public function update(SaveProductCategoryRequest $request): RedirectResponse
    {
        $original = (string) $request->validated('original');
        $name = $request->validated('name');
        $shop = $this->currentShop->get();

        DB::transaction(function () use ($shop, $original, $name, $request): void {
            if ($original !== '' && $original !== $name) {
                $this->categories->rename($shop, $original, $name);
            }

            // The products picked are on it now; the ones taken off it are left without a category.
            Product::query()->where('category', $name)->whereKeyNot($request->productIds())->update(['category' => null]);
            Product::query()->whereKey($request->productIds())->update(['category' => $name]);
            $this->categories->saveEnglishNames($shop, [$name => $request->validated('name_en')]);
        });

        Inertia::flash('success', __('Saved.'));

        return back();
    }

    public function destroy(Request $request): RedirectResponse
    {
        Gate::authorize('create', Product::class);

        $name = $request->validate(['name' => ['required', 'string', 'max:60']])['name'];
        $this->categories->remove($this->currentShop->get(), $name);

        Inertia::flash('success', __('Category “:name” removed. Its products stay, without a category.', ['name' => $name]));

        return back();
    }

    /**
     * The order the website shows the categories in.
     */
    public function order(Request $request): RedirectResponse
    {
        Gate::authorize('create', Product::class);

        $used = Product::query()->whereNotNull('category')->distinct()->pluck('category')->all();
        $names = $request->validate([
            'names' => ['required', 'array', 'max:200'],
            'names.*' => ['string', 'max:60', Rule::in($used)],
        ])['names'];

        $this->categories->saveOrder($this->currentShop->get(), $names);

        return back();
    }
}
