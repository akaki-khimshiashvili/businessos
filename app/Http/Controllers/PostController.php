<?php

namespace App\Http\Controllers;

use App\Enums\ChannelProvider;
use App\Http\Requests\Posts\StorePostRequest;
use App\Jobs\PublishPost;
use App\Models\AccountPost;
use App\Models\ChannelConnection;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Product;
use App\Services\Catalog\PostCaptionWriter;
use App\Services\Catalog\ProductService;
use App\Services\Channels\MetaApiException;
use App\Services\Channels\MetaClient;
use App\Services\Posts\AccountFeed;
use App\Services\Posts\PostCatalog;
use App\Services\Posts\PostPhotos;
use App\Services\Posts\PostStats;
use App\Services\Posts\TextTranslator;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Posts for the shop's Instagram account and Facebook Page: written here, published
 * now or at a set time, with each account's result.
 */
class PostController extends Controller
{
    public function __construct(private CurrentShop $currentShop) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Post::class);

        $posts = Post::query()->with('targets')->latest()->limit(60)->get();
        $sellsProducts = $this->currentShop->get()?->isShop() === true;
        $labelled = $sellsProducts ? $posts->flatMap(fn (Post $post): array => $this->labelledIds($post))->unique()->all() : [];
        $names = $sellsProducts ? Product::query()->whereKey($labelled)->pluck('name', 'id')->all() : [];

        return Inertia::render('Posts/Index', [
            'posts' => $posts->map(fn (Post $post): array => $this->listItem($post, $names))->all(),
            'canDelete' => $request->user()?->can('deleteAny', Post::class) ?? false,
            // Nothing to post to yet: the page points to Connected accounts.
            'hasAccounts' => ChannelConnection::query()->whereNot('provider', ChannelProvider::Whatsapp)->exists(),
            // Whose posts the page shows, as they look there (loaded a page at a time from posts.feed).
            'accounts' => ChannelConnection::query()->where('status', ChannelConnection::STATUS_ACTIVE)->whereNot('provider', ChannelProvider::Whatsapp)->orderByDesc('provider')->get()
                ->map(fn (ChannelConnection $connection): array => [
                    'id' => $connection->id,
                    'provider' => $connection->provider->value,
                    'name' => $connection->provider->value === 'instagram' && $connection->username ? $connection->username : $connection->name,
                    'isDemo' => $connection->is_demo,
                ])->all(),
            // For "Product in this post": what buyers asking about the post are told about.
            'products' => $sellsProducts ? Product::query()->where('is_active', true)->orderBy('name')->limit(500)->get(['id', 'name'])
                ->map(fn (Product $product): array => ['id' => $product->id, 'name' => $product->name])->all() : [],
        ]);
    }

    /**
     * One page of what is on an Instagram account or Facebook Page, every post (made here or not), for "Load more".
     */
    public function feed(Request $request, AccountFeed $feed): JsonResponse
    {
        Gate::authorize('viewAny', Post::class);

        $data = $request->validate([
            'account' => ['required', 'integer'],
            'after' => ['nullable', 'string', 'max:500'],
            // The post picker for "products from your posts" shows bigger pages.
            'limit' => ['nullable', 'integer', 'min:1', 'max:25'],
        ]);
        $connection = ChannelConnection::query()->where('status', ChannelConnection::STATUS_ACTIVE)->whereNot('provider', ChannelProvider::Whatsapp)->findOrFail($data['account']);

        try {
            return response()->json($feed->page($connection, $data['after'] ?? null, (int) ($data['limit'] ?? AccountFeed::PER_PAGE)));
        } catch (MetaApiException $exception) {
            Log::info('The account posts were not loaded', ['account' => $connection->id, 'error' => $exception->getMessage()]);

            return response()->json(['message' => $exception->isExpiredLogin()
                ? __('The login to this account expired. Reconnect it in Connected accounts.')
                : __('Instagram or Facebook did not answer. Try again in a minute.')], 502);
        }
    }

    /**
     * The owner says which products one photo of a post on the account shows (or none): buyers asking about the post
     * get their prices.
     */
    public function product(Request $request, PostCatalog $catalog): JsonResponse
    {
        Gate::authorize('create', Post::class);

        $data = $request->validate([
            'account' => ['required', 'integer'],
            'post' => ['required', 'string', 'max:100'],
            'photo' => ['sometimes', 'integer', 'min:0', 'max:19'],
            'products' => ['present', 'array', 'max:10'],
            'products.*' => ['integer', 'distinct', Rule::exists('products', 'id')->where('shop_id', $this->currentShop->id())],
        ]);
        $post = AccountPost::query()->where('channel_connection_id', $data['account'])->where('external_id', $data['post'])->firstOrFail();

        $catalog->choose($post, array_map(intval(...), $data['products']), (int) ($data['photo'] ?? 0));

        return response()->json(['productIds' => $post->productIds(), 'productTags' => $post->productTags()]);
    }

    /**
     * How one post on the account did (reach, views, likes, saves, clicks…), for the post's details.
     */
    public function stats(Request $request, PostStats $stats): JsonResponse
    {
        Gate::authorize('viewAny', Post::class);

        $data = $request->validate([
            'account' => ['required', 'integer'],
            'post' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_:-]+$/'],
        ]);
        $connection = ChannelConnection::query()->where('status', ChannelConnection::STATUS_ACTIVE)->whereNot('provider', ChannelProvider::Whatsapp)->findOrFail($data['account']);

        try {
            return response()->json($stats->for($connection, $data['post']));
        } catch (MetaApiException $exception) {
            Log::info('The post stats were not loaded', ['account' => $connection->id, 'error' => $exception->getMessage()]);

            return response()->json(['message' => match (true) {
                $exception->isExpiredLogin() => __('The login to this account expired. Reconnect it in Connected accounts.'),
                $exception->getCode() === 403 || str_contains($exception->getMessage(), '(#10)') || str_contains($exception->getMessage(), '(#200)') => __('Meta does not share this post’s numbers yet. Reconnect the account in Connected accounts and allow access to insights.'),
                default => __('Instagram or Facebook did not answer. Try again in a minute.'),
            }], 502);
        }
    }

    public function create(Request $request, MetaClient $meta, TextTranslator $translator): Response
    {
        Gate::authorize('create', Post::class);

        $sellsProducts = $this->currentShop->get()?->isShop() === true;
        $product = $sellsProducts && $request->integer('product') > 0 ? Product::query()->find($request->integer('product')) : null;

        return Inertia::render('Posts/Create', [
            // WhatsApp has no posts.
            'accounts' => ChannelConnection::query()->whereNot('provider', ChannelProvider::Whatsapp)->orderBy('provider')->get()->map(fn (ChannelConnection $connection): array => [
                'id' => $connection->id,
                'provider' => $connection->provider->value,
                'name' => $connection->provider->value === 'instagram' && $connection->username ? '@'.$connection->username : $connection->name,
                'isDemo' => $connection->is_demo,
                'active' => $connection->isActive(),
                // true / false from the login's permissions; null when Meta could not say (publishing will tell).
                'canPublish' => $connection->isActive() ? $meta->canPublish($connection) : false,
            ])->all(),
            // To label the photos with; the product's own picture is only there to recognise it by.
            'products' => $sellsProducts ? Product::query()->where('is_active', true)->orderBy('name')->limit(500)->get(['id', 'name', 'image_path'])->map(fn (Product $item): array => [
                'id' => $item->id,
                'name' => $item->name,
                'imageUrl' => ProductService::thumbUrl($item),
            ])->all() : [],
            // Opened from a product's page or a tip: the first photo starts labelled with it.
            'productId' => $product?->is_active ? $product->id : null,
            'canTranslate' => $translator->available(),
            'limits' => ['photos' => Post::MAX_PHOTOS, 'caption' => Post::MAX_CAPTION],
        ]);
    }

    public function store(StorePostRequest $request, PostPhotos $photos): RedirectResponse
    {
        $accounts = $request->accounts();
        $media = [];

        try {
            foreach (array_values($request->file('photos', [])) as $index => $file) {
                $photo = $photos->fromUpload($file, $this->currentShop->id());
                $productIds = $request->productsOnPhoto($index);
                $media[] = $productIds !== [] ? [...$photo, 'productIds' => $productIds] : $photo;
            }
        } catch (RuntimeException) {
            return back()->withErrors(['photos' => __('One of the files is not a photo that can be posted.')]);
        }

        $scheduledAt = $request->scheduledAt();

        $post = DB::transaction(function () use ($request, $accounts, $media, $scheduledAt): Post {
            $post = Post::create([
                'product_id' => collect($media)->pluck('productIds')->flatten()->filter()->first(),
                'created_by' => $request->user()?->id,
                'caption' => trim((string) $request->validated('caption')),
                'media' => $media,
                'status' => $scheduledAt !== null ? Post::SCHEDULED : Post::PUBLISHING,
                'scheduled_at' => $scheduledAt,
            ]);

            foreach ($accounts as $connection) {
                $post->targets()->create([
                    'channel_connection_id' => $connection->id,
                    'provider' => $connection->provider,
                    'account_name' => $connection->provider->value === 'instagram' && $connection->username ? '@'.$connection->username : $connection->name,
                    'status' => PostTarget::PENDING,
                ]);
            }

            return $post;
        });

        if ($scheduledAt === null) {
            PublishPost::dispatch($post->id);
            Inertia::flash('success', __('Publishing… It takes a few seconds.'));
        } else {
            Inertia::flash('success', __('Scheduled for :time.', ['time' => $scheduledAt->locale(app()->getLocale())->translatedFormat('j F, H:i')]));
        }

        return redirect()->route('posts.index');
    }

    /**
     * Tries the accounts that failed once more (after reconnecting, or when Meta was busy).
     */
    public function retry(Post $post): RedirectResponse
    {
        Gate::authorize('create', Post::class);

        $failed = $post->targets()->where('status', PostTarget::FAILED);

        if (! (clone $failed)->exists()) {
            return back();
        }

        $failed->update(['status' => PostTarget::PENDING, 'error' => null]);
        $post->update(['status' => Post::PUBLISHING]);
        PublishPost::dispatch($post->id);
        Inertia::flash('success', __('Trying again…'));

        return back();
    }

    /**
     * Takes it off the list (and cancels it when it was scheduled). What is already on Instagram or Facebook stays there.
     */
    public function destroy(Post $post): RedirectResponse
    {
        Gate::authorize('delete', $post);

        if ($post->status === Post::PUBLISHING) {
            return back()->withErrors(['post' => __('It is being published right now. Try again in a minute.')]);
        }

        $wasScheduled = $post->status === Post::SCHEDULED;
        $post->delete();
        Inertia::flash('success', $wasScheduled ? __('The scheduled post was cancelled.') : __('Removed from the list. It stays on Instagram and Facebook.'));

        return back();
    }

    /**
     * The owner's own post text in another language, to copy or add to the caption. Nothing is written for them.
     */
    public function translate(Request $request, TextTranslator $translator): JsonResponse
    {
        Gate::authorize('create', Post::class);

        $data = $request->validate([
            'text' => ['required', 'string', 'max:'.Post::MAX_CAPTION],
            // A language's name, in any language ("English", "ქართული"): letters only.
            'language' => ['required', 'string', 'max:40', 'regex:/^[\p{L}\p{M} ()\-]+$/u'],
        ]);

        if (! $translator->available()) {
            return response()->json(['message' => __('Automatic translation is not set up.')], 503);
        }

        $translation = $translator->translate($data['text'], $data['language'], $this->currentShop->get());

        return $translation === null
            ? response()->json(['message' => __('The translation did not come through. Try again in a minute.')], 502)
            : response()->json(['translation' => $translation]);
    }

    /**
     * An AI caption for the products in the post: prices, sizes in stock, delivery and how to order.
     */
    public function caption(Request $request, PostCaptionWriter $writer): JsonResponse
    {
        Gate::authorize('create', Post::class);

        $data = $request->validate([
            'product' => ['required_without:products', 'integer'],
            'products' => ['array', 'max:10'],
            'products.*' => ['integer'],
            'language' => ['nullable', Rule::in(['ka', 'en'])],
        ]);
        $ids = array_values(array_unique(array_map(intval(...), $data['products'] ?? [$data['product']])));
        // In the order asked: the first photo's product leads the caption. Another shop's product is not found.
        $products = array_map(fn (int $id): Product => Product::query()->findOrFail($id), $ids);

        return response()->json($writer->write($products, $this->currentShop->get(), $data['language'] ?? null));
    }

    /**
     * @return list<int>
     */
    private function labelledIds(Post $post): array
    {
        $ids = [...array_merge([], ...array_column($post->media, 'productIds')), (int) $post->product_id];

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * @param  array<int, string>  $names  The shop's product names by id
     * @return array<string, mixed>
     */
    private function listItem(Post $post, array $names): array
    {
        $when = fn (?Carbon $time): ?string => $time?->locale(app()->getLocale())->translatedFormat('j F, H:i');

        return [
            'id' => $post->id,
            'caption' => $post->caption,
            'status' => $post->status,
            'photos' => array_map(fn (int $index): string => PostPhotos::signedPath($post, $index, now()->addMinutes(30)), array_keys($post->media)),
            // Every product labelled on its photos.
            'product' => implode(', ', array_filter(array_map(fn (int $id): ?string => $names[$id] ?? null, $this->labelledIds($post)))) ?: null,
            'scheduledAt' => $when($post->scheduled_at),
            'publishedAt' => $when($post->published_at),
            'createdAt' => $when($post->created_at),
            'targets' => $post->targets->map(fn (PostTarget $target): array => [
                'id' => $target->id,
                'provider' => $target->provider->value,
                'account' => $target->account_name,
                'status' => $target->status,
                'permalink' => $target->permalink,
                'error' => $target->error,
            ])->all(),
        ];
    }
}
