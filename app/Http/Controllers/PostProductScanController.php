<?php

namespace App\Http\Controllers;

use App\Enums\ChannelProvider;
use App\Http\Requests\Products\AddPostProductsRequest;
use App\Jobs\ReadPostsForProducts;
use App\Jobs\TranslateCatalog;
use App\Models\AccountPost;
use App\Models\ChannelConnection;
use App\Models\PostProductScan;
use App\Models\Product;
use App\Models\ProductImport;
use App\Models\ProductPhoto;
use App\Services\Catalog\CatalogTranslator;
use App\Services\Catalog\OptionLists;
use App\Services\Catalog\ProductService;
use App\Services\Posts\PostCatalog;
use App\Services\Website\ProductPhotos;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Setting up a store from its posts: read the latest posts of a connected Instagram account or Facebook Page, show the
 * products they seem to sell, and add the ones the owner picks to the catalog in one go.
 */
class PostProductScanController extends Controller
{
    public function create(): Response
    {
        Gate::authorize('create', ProductImport::class);

        return $this->page(null);
    }

    public function store(Request $request, CurrentShop $currentShop): RedirectResponse
    {
        Gate::authorize('create', ProductImport::class);

        $data = $request->validate([
            'account' => ['required', 'integer'],
            // The posts the owner tapped; none means the latest ones.
            'posts' => ['nullable', 'array', 'max:'.PostProductScan::POST_LIMIT],
            'posts.*' => ['required', 'string', 'max:100', 'distinct'],
        ], [
            'posts.max' => __('You can choose up to :count posts at a time.', ['count' => PostProductScan::POST_LIMIT]),
        ]);
        $connection = $this->accounts()->findOrFail($data['account']);

        // Only the latest read is kept. Photos already copied into products are their own files.
        foreach (PostProductScan::query()->get() as $old) {
            Storage::disk(config('filesystems.default'))->deleteDirectory($old->folder());
            $old->delete();
        }

        $scan = PostProductScan::create([
            'user_id' => $request->user()?->id,
            'channel_connection_id' => $connection->id,
            'post_ids' => array_values($data['posts'] ?? []) ?: null,
            'status' => PostProductScan::READING,
        ]);

        ReadPostsForProducts::dispatch($scan->id);

        return redirect()->route('products.from-posts.show', $scan);
    }

    public function show(PostProductScan $scan): Response
    {
        Gate::authorize('create', ProductImport::class);

        return $this->page($scan);
    }

    /**
     * One photo of one suggestion (an index into its photo choices), through the short-lived link the page was given.
     */
    public function photo(PostProductScan $scan, string $key, int $index): StreamedResponse
    {
        Gate::authorize('create', ProductImport::class);

        $item = collect($scan->items ?? [])->firstWhere('key', $key);
        $path = is_array($item) ? ($item['photoChoices'][$index] ?? null) : null;

        abort_if($path === null || ! Storage::disk(config('filesystems.default'))->exists($path), 404);

        return Storage::disk(config('filesystems.default'))->response($path, 'post-photo.jpg', [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=1800',
        ]);
    }

    public function add(AddPostProductsRequest $request, PostProductScan $scan, ProductService $products, PostCatalog $catalog): RedirectResponse
    {
        Gate::authorize('create', ProductImport::class);

        $items = $scan->items ?? [];
        $added = 0;
        $needsTranslation = false;
        $options = $this->optionLists();

        foreach ($request->products() as $chosen) {
            $index = array_search($chosen['baseKey'], array_column($items, 'key'), true);

            if ($index === false || (! $chosen['isExtra'] && $items[$index]['addedProductId'] !== null)) {
                continue;
            }

            $item = $items[$index];
            $picked = array_slice($chosen['photos'] ?? $item['photos'], 0, 1 + ProductPhoto::MAX);
            $paths = array_map(fn (int $photo): ?string => $item['photoChoices'][$photo] ?? null, $picked);
            $product = $products->save(
                new Product,
                [
                    'name' => $chosen['name'],
                    // An English name read for the old name does not fit a name the owner changed.
                    'name_en' => $chosen['name'] === $item['name'] ? $item['nameEn'] : null,
                    'sell_price' => $chosen['price'],
                    'cost_price' => 0,
                    'description' => $chosen['description'],
                    'ai_notes' => $chosen['ai_notes'],
                    'category' => $chosen['category'],
                    'is_active' => true,
                    'image_path' => $this->copyPhoto($paths[0] ?? null, $scan->shop_id),
                ],
                $this->variants($options?->canonicalAll(0, $chosen['sizes']) ?? $chosen['sizes'], $options?->canonicalAll(1, $chosen['colors']) ?? $chosen['colors'], $chosen['stock']),
            );

            $position = 0;

            foreach (array_slice($paths, 1) as $extra) {
                $path = $this->copyPhoto($extra, $scan->shop_id);

                if ($path !== null) {
                    $product->photos()->create(['shop_id' => $product->shop_id, 'path' => $path, 'position' => ++$position]);
                    defer(fn () => app(ProductPhotos::class)->prepare($path));
                }
            }

            $this->linkPosts($scan, $item, $product, array_values(array_filter($paths)), $catalog);

            if (! $chosen['isExtra']) {
                $items[$index]['addedProductId'] = $product->id;
                $scan->forceFill(['items' => $items])->save();
            }

            $added++;
            $needsTranslation = $needsTranslation || blank($product->name_en);
        }

        if ($needsTranslation && app(CatalogTranslator::class)->available()) {
            TranslateCatalog::dispatch($scan->shop_id);
        }

        Inertia::flash('success', __(':count products added.', ['count' => $added]));

        return redirect()->route('products.index');
    }

    /**
     * @return Builder<ChannelConnection>
     */
    private function accounts(): Builder
    {
        return ChannelConnection::query()->where('status', ChannelConnection::STATUS_ACTIVE)->whereNot('provider', ChannelProvider::Whatsapp);
    }

    private function page(?PostProductScan $scan): Response
    {
        $recent = $scan === null ? PostProductScan::query()->with('channelConnection')->latest('id')->first() : null;

        return Inertia::render('Products/FromPosts', [
            'accounts' => $this->accounts()->orderByDesc('provider')->get()->map(fn (ChannelConnection $connection): array => [
                'id' => $connection->id,
                'provider' => $connection->provider->value,
                'name' => $this->accountName($connection),
                'isDemo' => $connection->is_demo,
            ])->all(),
            'scan' => $scan !== null ? $this->present($scan) : null,
            'optionLists' => $this->optionLists()?->toArray(),
            'recent' => $recent !== null ? [
                'id' => $recent->id,
                'accountName' => $this->accountName($recent->channelConnection),
                'status' => $recent->status,
                'itemCount' => count($recent->items ?? []),
                'date' => $recent->created_at->locale(app()->getLocale())->translatedFormat('j F, H:i'),
            ] : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(PostProductScan $scan): array
    {
        $scan->loadMissing('channelConnection');
        $options = $this->optionLists();

        return [
            'id' => $scan->id,
            'status' => $scan->status,
            'accountName' => $this->accountName($scan->channelConnection),
            'provider' => $scan->channelConnection->provider->value,
            'postsRead' => $scan->posts_read,
            'selectedCount' => $scan->post_ids !== null ? count($scan->post_ids) : null,
            'limit' => $scan->post_ids !== null ? count($scan->post_ids) : PostProductScan::POST_LIMIT,
            'byAi' => $scan->by_ai,
            'error' => $scan->error,
            'items' => array_map(function (array $item) use ($scan, $options): array {
                $existing = $item['existingProductId'] !== null ? Product::query()->find($item['existingProductId'], ['id', 'name']) : null;

                return [
                    'key' => $item['key'],
                    'postIds' => $item['postIds'],
                    'permalink' => $item['permalink'],
                    'photos' => array_map(fn (int $photo): array => [
                        'url' => URL::temporarySignedRoute('products.from-posts.photo', now()->addMinutes(30), ['scan' => $scan->id, 'key' => $item['key'], 'index' => $photo], absolute: false),
                        'chosen' => in_array($photo, $item['photos'], true),
                    ], array_keys($item['photoChoices'])),
                    'chosenOrder' => $item['photos'],
                    'name' => $item['name'],
                    'price' => $item['price'] !== null ? Money::toInput($item['price']) : null,
                    'sizes' => $options?->canonicalAll(0, $item['sizes']) ?? $item['sizes'],
                    'colors' => $options?->canonicalAll(1, $item['colors']) ?? $item['colors'],
                    'category' => $item['category'],
                    'description' => $item['description'],
                    'existingProduct' => $existing !== null ? ['id' => $existing->id, 'name' => $existing->name] : null,
                    'addedProductId' => $item['addedProductId'],
                ];
            }, $scan->items ?? []),
        ];
    }

    private function accountName(ChannelConnection $connection): string
    {
        return $connection->provider === ChannelProvider::Instagram && $connection->username ? '@'.ltrim($connection->username, '@') : $connection->name;
    }

    /**
     * A copy of one of the scan's photos as the product's own file (the scan's folder is cleared with the next read).
     */
    private function copyPhoto(?string $path, int $shopId): ?string
    {
        $disk = Storage::disk(config('filesystems.default'));

        if ($path === null || ! $disk->exists($path)) {
            return null;
        }

        $copy = "products/{$shopId}/".Str::uuid()->toString().'.jpg';

        return $disk->copy($path, $copy) ? $copy : null;
    }

    /** The ready sizes and colors of the shop, for picking instead of typing. */
    private function optionLists(): ?OptionLists
    {
        $shop = app(CurrentShop::class)->get();

        return $shop !== null ? new OptionLists($shop) : null;
    }

    /**
     * Every size in every colour, each with the same stock.
     *
     * @param  list<string>  $sizes
     * @param  list<string>  $colors
     * @return list<array{id: int|null, size: string|null, color: string|null, stock_qty: int}>
     */
    private function variants(array $sizes, array $colors, int $stock): array
    {
        $variants = [];

        foreach ($sizes === [] ? [null] : $sizes as $size) {
            foreach ($colors === [] ? [null] : $colors as $color) {
                $variants[] = ['id' => null, 'size' => $size, 'color' => $color, 'stock_qty' => $stock];
            }
        }

        return $variants;
    }

    /**
     * The posts the product came from show it, on the photos it was made from: buyers who answer, share or link one are
     * told its price. A post can show several products.
     *
     * @param  array{postIds: list<string>, permalink: string|null}  $item
     * @param  list<string>  $paths  The product's chosen photos, among the scan's
     */
    private function linkPosts(PostProductScan $scan, array $item, Product $product, array $paths, PostCatalog $catalog): void
    {
        foreach ($item['postIds'] as $position => $postId) {
            $permalink = $position === 0 ? $item['permalink'] : null;
            $post = AccountPost::query()->firstOrCreate(
                ['channel_connection_id' => $scan->channel_connection_id, 'external_id' => $postId],
                ['shop_id' => $scan->shop_id, 'permalink' => $permalink, 'shortcode' => AccountPost::shortcodeOf($permalink)],
            );

            // A scan's photo is named after its post and its place in it: "{post}-{number}.jpg".
            $file = '/^'.preg_quote((string) preg_replace('/[^A-Za-z0-9_-]/', '_', $postId), '/').'-(\d+)\.jpg$/';
            $photos = [];

            foreach ($paths as $path) {
                if (preg_match($file, basename($path), $match) === 1) {
                    $photos[] = (int) $match[1] - 1;
                }
            }

            $catalog->add($post, array_map(fn (int $photo): array => ['productId' => $product->id, 'photo' => $photo], $photos === [] ? [0] : $photos));
        }
    }
}
