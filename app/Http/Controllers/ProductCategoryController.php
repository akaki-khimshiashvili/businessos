<?php

namespace App\Http\Controllers;

use App\Enums\ShopType;
use App\Http\Requests\Products\SaveProductCategoryRequest;
use App\Models\Product;
use App\Rules\NoMarkup;
use App\Services\Catalog\CatalogTranslator;
use App\Services\Catalog\CategoryPhotos;
use App\Services\Catalog\ProductCategories;
use App\Services\Catalog\ProductService;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Categories page (from Products): the shelves the shop's website groups products on. The owner sorts products
 * into them automatically when they want to, and makes, renames, orders and removes them by hand.
 *
 * A category is the text on its products (products.category); its place in the order is kept on the shop.
 */
class ProductCategoryController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private ProductCategories $categories, private CategoryPhotos $photos) {}

    public function index(): Response
    {
        Gate::authorize('create', Product::class);

        $shop = $this->currentShop->get();
        $counts = Product::query()->whereNotNull('category')->where('category', '!=', '')
            ->selectRaw('category, count(*) as products')->groupBy('category')->pluck('products', 'category')
            ->map(fn (mixed $count): int => (int) $count)->all();

        $arranged = $this->categories->arrange($shop, $counts);
        $english = $this->categories->englishNames($shop, array_column($arranged, 'name'));

        $chosen = $this->photos->chosen($shop);

        return Inertia::render('Products/Categories', [
            'categories' => array_map(fn (array $category): array => [
                ...$category,
                'nameEn' => $english[$category['name']] ?? null,
                'photo' => $this->photoChoice($chosen[$category['name']] ?? null),
            ], $arranged),
            'canTranslate' => app(CatalogTranslator::class)->available(),
            'products' => Product::query()->orderByDesc('is_active')->orderBy('name')->get(['id', 'name', 'category', 'image_path', 'is_active'])
                ->map(fn (Product $product): array => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'category' => filled($product->category) ? $product->category : null,
                    'imageUrl' => ProductService::thumbUrl($product),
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

    /**
     * Puts products on a category straight from the products list (the ones without a category). A new name makes it.
     */
    public function assign(SaveProductCategoryRequest $request): RedirectResponse
    {
        $name = $request->validated('name');
        $shop = $this->currentShop->get();
        $isNew = Product::query()->where('category', $name)->doesntExist();

        $moved = Product::query()->whereKey($request->productIds())->update(['category' => $name]);

        if ($isNew && $moved > 0) {
            $this->categories->saveOrder($shop, [...$this->categories->ownOrder($shop), $name]);
        }

        Inertia::flash('success', trans_choice('{1} 1 product moved to “:name”.|[2,*] :count products moved to “:name”.', max(1, $moved), ['count' => $moved, 'name' => $name]));

        // Not back(): the list may have scrolled on to a later page, and it starts over without the moved ones.
        return redirect()->route('products.index', array_filter(['q' => $request->string('q')->toString(), 'category' => 'none']));
    }

    public function store(SaveProductCategoryRequest $request): RedirectResponse
    {
        $name = $request->validated('name');
        $shop = $this->currentShop->get();
        $upload = $this->storeUpload($request);

        Product::query()->whereKey($request->productIds())->update(['category' => $name]);
        $this->categories->saveOrder($shop, [...$this->categories->ownOrder($shop), $name]);
        $this->categories->saveEnglishNames($shop, [$name => $request->validated('name_en')]);
        $this->savePhoto($request, $name, $upload);

        Inertia::flash('success', __('Category “:name” made.', ['name' => $name]));

        return back();
    }

    public function update(SaveProductCategoryRequest $request): RedirectResponse
    {
        $original = (string) $request->validated('original');
        $name = $request->validated('name');
        $shop = $this->currentShop->get();
        $upload = $this->storeUpload($request);

        DB::transaction(function () use ($shop, $original, $name, $request): void {
            if ($original !== '' && $original !== $name) {
                $this->categories->rename($shop, $original, $name);
            }

            // The products picked are on it now; the ones taken off it are left without a category.
            Product::query()->where('category', $name)->whereKeyNot($request->productIds())->update(['category' => null]);
            Product::query()->whereKey($request->productIds())->update(['category' => $name]);
            $this->categories->saveEnglishNames($shop, [$name => $request->validated('name_en')]);
        });
        $this->savePhoto($request, $name, $upload);

        Inertia::flash('success', __('Saved.'));

        return back();
    }

    public function destroy(Request $request): RedirectResponse
    {
        Gate::authorize('create', Product::class);

        $name = $request->validate(['name' => ['required', 'string', new NoMarkup, 'max:60']])['name'];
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
            'names.*' => ['string', new NoMarkup, 'max:60', Rule::in($used)],
        ])['names'];

        $this->categories->saveOrder($this->currentShop->get(), $names);

        return back();
    }

    /**
     * An uploaded category photo, for the team's own pages (this one and the website preview).
     */
    public function photo(string $photo): StreamedResponse
    {
        $path = CategoryPhotos::path((int) $this->currentShop->id(), $photo);
        abort_unless(Storage::disk(config('filesystems.default'))->exists($path), 404);

        return Storage::disk(config('filesystems.default'))->response($path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    /**
     * Kept before anything else changes, so a file that is not a photo leaves the category as it was.
     */
    private function storeUpload(SaveProductCategoryRequest $request): ?string
    {
        if ($request->validated('photo_source') !== 'upload') {
            return null;
        }

        try {
            return $this->photos->store((int) $this->currentShop->id(), (string) $request->file('photo')?->get());
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['photo' => __('This file is not a photo the website can show. Try a JPG or PNG.')]);
        }
    }

    private function savePhoto(SaveProductCategoryRequest $request, string $name, ?string $upload): void
    {
        $shop = $this->currentShop->get();

        match ($request->validated('photo_source')) {
            'auto' => $this->photos->choose($shop, $name, null),
            'product' => $this->photos->choose($shop, $name, ['product' => (int) $request->validated('photo_product_id')]),
            'upload' => $this->photos->choose($shop, $name, ['file' => (string) $upload]),
            default => null,
        };
    }

    /**
     * @param  array{product: int}|array{file: string}|null  $choice
     * @return array{source: string, productId: int|null, url: string|null}
     */
    private function photoChoice(?array $choice): array
    {
        return [
            'source' => match (true) {
                isset($choice['product']) => 'product',
                isset($choice['file']) => 'upload',
                default => 'auto',
            },
            'productId' => $choice['product'] ?? null,
            'url' => isset($choice['file']) ? route('products.categories.photo', ['photo' => $choice['file']]) : null,
        ];
    }
}
