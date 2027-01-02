<?php

namespace App\Services\Posts;

use App\Models\AccountPost;
use App\Models\ChannelConnection;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Product;
use App\Services\Catalog\ImageFingerprint;
use App\Services\Catalog\ProductPhotoMatcher;
use App\Services\Channels\MetaApiException;
use App\Services\Channels\MetaClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The shop's own posts with the product each one shows, so a buyer who answers a post, shares it, pastes its link or
 * sends a screenshot of it is told that product's price and stock (no AI needed, so it costs nothing).
 *
 * The recent posts of every Instagram account and Facebook Page are brought in every hour, a Page's also when Facebook tells of a change. Each is linked to a product:
 * the owner's choice first (never overwritten), then the products labelled on its photos when it was posted from here, the product named in its
 * caption, or the product whose photo it is. Runs in the current shop.
 */
class PostCatalog
{
    /** How many of an account's newest posts are kept. */
    public const MAX_POSTS = 100;

    /** Posts asked of Meta per call. */
    private const PAGE_SIZE = 25;

    /** A screenshot's best post must beat the next one by this many bits (as for product photos). */
    private const MARGIN = 4;

    public function __construct(private MetaClient $meta, private ImageFingerprint $fingerprint, private ProductPhotoMatcher $photos) {}

    /**
     * Brings the account's newest posts and links each to its product. Returns how many posts it has.
     *
     * @throws MetaApiException
     */
    public function sync(ChannelConnection $connection, int $most = self::MAX_POSTS): int
    {
        $names = $this->productNames();
        $after = null;
        $count = 0;

        do {
            $page = $this->meta->accountPosts($connection, $after, self::PAGE_SIZE);

            foreach ($page['items'] as $item) {
                $this->remember($connection, $item, $names);
                $count++;
            }

            $after = $page['next'];
        } while ($after !== null && $count < $most);

        return $count;
    }

    /**
     * Brings the newest posts now, for a message about a post not seen yet (it may have been published since the hourly
     * sync). At most once in a few minutes per account. False when nothing was asked, or Meta did not answer.
     */
    public function catchUp(ChannelConnection $connection): bool
    {
        if ($connection->is_demo || ! Cache::add("posts.caught-up.{$connection->id}", true, now()->addMinutes(5))) {
            return false;
        }

        try {
            return $this->sync($connection, self::PAGE_SIZE) > 0;
        } catch (MetaApiException) {
            return false;
        }
    }

    /**
     * Keeps the posts the Posts page just listed (their pictures are fingerprinted at the next hourly sync) and returns
     * what each photo of each shows, by Meta's id: so the owner can see and set it right away.
     *
     * @param  list<array{id: string, caption: string|null, permalink: string|null, imageUrl: string|null, publishedAt: string|null}>  $items
     * @return array<string, list<array{productId: int, photo: int}>>
     */
    public function listed(ChannelConnection $connection, array $items): array
    {
        $names = $this->productNames();
        $products = [];

        foreach ($items as $item) {
            $products[$item['id']] = $this->remember($connection, $item, $names, withPicture: false)->productTags();
        }

        return $products;
    }

    /**
     * The products of the post a message points at (a story reply, a shared post or reel, a comment): by Meta's id.
     *
     * @return list<int>
     */
    public function productsForPost(ChannelConnection $connection, ?string $mediaId, ?string $postId): array
    {
        $ids = array_values(array_filter([$mediaId, $postId], fn (?string $id): bool => $id !== null && $id !== ''));

        if ($ids === []) {
            return [];
        }

        $post = AccountPost::query()->where('channel_connection_id', $connection->id)->whereIn('external_id', $ids)->showingProducts()->first();

        if ($post !== null) {
            return $post->productIds();
        }

        return $this->productsPostedHere(PostTarget::query()->where('channel_connection_id', $connection->id)->whereIn('external_id', $ids));
    }

    /**
     * The products of the shop's posts whose links are in a message ("how much is this? instagram.com/p/C9xYz/").
     *
     * @return list<int>
     */
    public function productsForLinks(string $text): array
    {
        preg_match_all('~https?://[^\s<>"\']+~iu', $text, $matches);
        $ids = [];

        foreach ($matches[0] as $url) {
            array_push($ids, ...$this->productsForLink($url));
        }

        return array_values(array_unique($ids));
    }

    /**
     * The products of the shop's post a screenshot (or a saved copy) of the post shows, when the post's picture clearly
     * is in one of the pictures.
     *
     * @param  list<string>  $pictures
     * @return list<int>
     */
    public function productsForPicture(array $pictures): array
    {
        $variants = array_merge([], ...array_map(fn (string $bytes): array => $this->fingerprint->variants($bytes), $pictures));

        if ($variants === []) {
            return [];
        }

        // Several posts may show the same products: what counts is what they show, so the closest post for each.
        $scores = AccountPost::query()
            ->whereNotNull('image_hash')
            ->showingProducts()
            ->with('products')
            ->get()
            ->map(fn (AccountPost $post): array => [
                'productIds' => $post->productIds(),
                'distance' => min(array_map(fn (string $hash): int => $this->fingerprint->distance($hash, (string) $post->image_hash), $variants)),
            ])
            ->sortBy('distance')
            ->unique(fn (array $score): string => implode(',', $score['productIds']))
            ->values();

        $best = $scores->first();
        $runnerUp = $scores->get(1);

        if ($best === null || $best['distance'] > ImageFingerprint::MAX_DISTANCE
            || ($runnerUp !== null && $runnerUp['distance'] - $best['distance'] < self::MARGIN)) {
            return [];
        }

        return $best['productIds'];
    }

    /**
     * The business's own post a message points at: by Meta's id, by a link to it, or (a share that comes as a bare
     * picture) by its picture. Null when it is none of the posts brought in, e.g. someone else's post.
     *
     * @param  list<string>  $pictures
     */
    public function ownPost(ChannelConnection $connection, ?string $mediaId, ?string $postId, string $text, array $pictures = []): ?AccountPost
    {
        $ids = array_values(array_filter([$mediaId, $postId], fn (?string $id): bool => $id !== null && $id !== ''));
        $post = $ids === [] ? null : AccountPost::query()->where('channel_connection_id', $connection->id)->whereIn('external_id', $ids)->first();

        if ($post !== null) {
            return $post;
        }

        preg_match_all('~https?://[^\s<>"\']+~iu', $text, $matches);

        foreach ($matches[0] as $url) {
            $shortcode = AccountPost::shortcodeOf($url);
            $post = match (true) {
                $shortcode !== null => AccountPost::query()->where('shortcode', $shortcode)->first(),
                $this->isFacebookLink($url) => $this->facebookPostLinked($url, AccountPost::query()->whereNull('shortcode')->get()),
                default => null,
            };

            if ($post !== null) {
                return $post;
            }
        }

        $variants = array_merge([], ...array_map(fn (string $bytes): array => $this->fingerprint->variants($bytes), $pictures));

        if ($variants === []) {
            return null;
        }

        $scores = AccountPost::query()
            ->whereNotNull('image_hash')
            ->get()
            ->map(fn (AccountPost $post): array => [
                'post' => $post,
                'distance' => min(array_map(fn (string $hash): int => $this->fingerprint->distance($hash, (string) $post->image_hash), $variants)),
            ])
            ->sortBy('distance')
            ->values();

        $best = $scores->first();
        $runnerUp = $scores->get(1);

        if ($best === null || $best['distance'] > ImageFingerprint::MAX_DISTANCE
            || ($runnerUp !== null && $runnerUp['distance'] - $best['distance'] < self::MARGIN)) {
            return null;
        }

        return $best['post'];
    }

    /**
     * The owner sets (or clears) the products one photo of a post shows: kept whatever the automatic checks find later.
     *
     * @param  list<int>  $productIds
     */
    public function choose(AccountPost $post, array $productIds, int $photo = 0): void
    {
        $this->tag($post, [
            ...array_filter($post->productTags(), fn (array $tag): bool => $tag['photo'] !== $photo),
            ...array_map(fn (int $id): array => ['productId' => $id, 'photo' => $photo], $productIds),
        ], AccountPost::SOURCE_OWNER);
    }

    /**
     * Products made from a post join what the owner already put on it: a carousel can show a different one on every
     * photo, and one photo several. What was only guessed before is replaced.
     *
     * @param  list<array{productId: int, photo: int}>  $tags
     */
    public function add(AccountPost $post, array $tags): void
    {
        $kept = $post->product_source === AccountPost::SOURCE_OWNER ? $post->productTags() : [];

        $this->tag($post, [...$kept, ...$tags], AccountPost::SOURCE_OWNER);
    }

    /**
     * @param  array<array-key, array{productId: int, photo: int}>  $tags
     */
    private function tag(AccountPost $post, array $tags, string $source): void
    {
        // Stable, so the products of one photo stay in the order they were picked.
        $tags = collect($tags)->unique(fn (array $tag): string => $tag['productId'].':'.$tag['photo'])->sortBy('photo')->values();

        $post->fill(['product_id' => $tags->first()['productId'] ?? null, 'product_source' => $source])->save();
        $post->products()->detach();

        foreach ($tags as ['productId' => $id, 'photo' => $on]) {
            $post->products()->attach($id, ['photo' => $on]);
        }

        $post->unsetRelation('products');
    }

    /**
     * @param  array{id: string, caption: string|null, permalink: string|null, imageUrl: string|null, publishedAt: string|null}  $item
     * @param  list<array{id: int, name: string}>  $names
     */
    private function remember(ChannelConnection $connection, array $item, array $names, bool $withPicture = true): AccountPost
    {
        // Claimed before the slow work below: the hourly sync and the Posts page can meet the same new post at once.
        $post = AccountPost::query()->firstOrCreate(['channel_connection_id' => $connection->id, 'external_id' => $item['id']], ['shop_id' => $connection->shop_id]);
        $post->fill([
            'shop_id' => $connection->shop_id,
            'permalink' => $item['permalink'],
            'shortcode' => AccountPost::shortcodeOf($item['permalink']),
            'caption' => $item['caption'],
            'published_at' => $item['publishedAt'],
        ]);

        // The picture is fetched once: a post's photo does not change.
        if ($withPicture && $post->image_hash === null && $item['imageUrl'] !== null) {
            $file = $this->meta->download($item['imageUrl']);
            $post->image_hash = $file !== null ? $this->fingerprint->of($file['bytes']) : null;
        }

        // Products already on the photos (chosen by the owner, or labelled when posted from here) stay as they are.
        $settled = $post->product_source === AccountPost::SOURCE_OWNER || ($post->exists && $post->products()->exists());
        $labelled = $settled ? [] : $this->tagsPostedHere(PostTarget::query()->where('channel_connection_id', $connection->id)->where('external_id', $post->external_id));

        if ($labelled !== []) {
            $this->tag($post, $labelled, AccountPost::SOURCE_APP);

            return $post;
        }

        if (! $settled) {
            [$post->product_id, $post->product_source] = $this->productOf($post, $names);
        }

        $post->save();

        return $post;
    }

    /**
     * What an unlabelled post shows: the product named in its caption, or whose photo it is.
     *
     * @param  list<array{id: int, name: string}>  $names
     * @return array{0: int|null, 1: string|null}
     */
    private function productOf(AccountPost $post, array $names): array
    {
        $caption = mb_strtolower((string) $post->caption);

        foreach ($names as ['id' => $id, 'name' => $name]) {
            if ($caption !== '' && str_contains($caption, $name)) {
                return [$id, AccountPost::SOURCE_CAPTION];
            }
        }

        $product = $post->image_hash !== null ? $this->photos->matchFingerprints([$post->image_hash]) : null;

        return $product !== null ? [$product->id, AccountPost::SOURCE_PHOTO] : [null, null];
    }

    /**
     * What the photos of a post made here show (the posts are this shop's: PostTarget has no shop of its own).
     *
     * @param  Builder<PostTarget>  $targets
     * @return list<array{productId: int, photo: int}>
     */
    private function tagsPostedHere(Builder $targets): array
    {
        // whereHas applies Post's shop scope: only this shop's posts.
        foreach ($targets->whereHas('post')->with('post')->get() as $target) {
            $tags = $target->post instanceof Post ? $target->post->productTags() : [];

            if ($tags !== []) {
                return $tags;
            }
        }

        return [];
    }

    /**
     * @param  Builder<PostTarget>  $targets
     * @return list<int>
     */
    private function productsPostedHere(Builder $targets): array
    {
        return array_values(array_unique(array_column($this->tagsPostedHere($targets), 'productId')));
    }

    /**
     * @return list<int>
     */
    private function productsForLink(string $url): array
    {
        $shortcode = AccountPost::shortcodeOf($url);

        if ($shortcode !== null) {
            $post = AccountPost::query()->where('shortcode', $shortcode)->showingProducts()->first();

            if ($post !== null) {
                return $post->productIds();
            }

            // Posted from here but not brought in yet.
            return $this->productsPostedHere(PostTarget::query()->where('permalink', 'like', "%/{$shortcode}/%"));
        }

        if (! $this->isFacebookLink($url)) {
            return [];
        }

        return $this->facebookPostLinked($url, $this->facebookPosts())?->productIds() ?? [];
    }

    private function isFacebookLink(string $url): bool
    {
        return preg_match('~(?:facebook\.com|fb\.com|fb\.watch)~i', $url) === 1;
    }

    /**
     * Facebook links come in many shapes: the stored link itself, or one with the post's number in it.
     *
     * @param  Collection<int, AccountPost>  $posts
     */
    private function facebookPostLinked(string $url, Collection $posts): ?AccountPost
    {
        $link = $this->normalized($url);

        return $posts->first(function (AccountPost $post) use ($link, $url): bool {
            $number = str_contains($post->external_id, '_') ? substr($post->external_id, strpos($post->external_id, '_') + 1) : $post->external_id;

            // The number may be in the query ("permalink.php?story_fbid=…"), so the whole link is searched for it.
            return ($post->permalink !== null && $this->normalized($post->permalink) === $link)
                || preg_match('~(?<!\d)'.preg_quote($number, '~').'(?!\d)~', $url) === 1;
        });
    }

    /**
     * @return Collection<int, AccountPost>
     */
    private function facebookPosts(): Collection
    {
        return AccountPost::query()
            ->showingProducts()
            ->whereNull('shortcode')
            ->with('products')
            ->get();
    }

    private function normalized(string $url): string
    {
        $url = mb_strtolower(preg_replace('~[?#].*$~', '', $url) ?? $url);

        return rtrim(preg_replace('~^https?://(?:www\.|m\.|web\.)?~', '', $url) ?? $url, '/');
    }

    /**
     * The shop's product names (and English names), longest first, so "black evening dress" wins over "dress".
     *
     * @return list<array{id: int, name: string}>
     */
    private function productNames(): array
    {
        $names = [];

        foreach (Product::query()->where('is_active', true)->get(['id', 'name', 'name_en']) as $product) {
            foreach (array_unique([mb_strtolower(trim($product->name)), mb_strtolower(trim((string) $product->name_en))]) as $name) {
                if (mb_strlen($name) >= 4) {
                    $names[] = ['id' => $product->id, 'name' => $name];
                }
            }
        }

        usort($names, fn (array $a, array $b): int => mb_strlen($b['name']) <=> mb_strlen($a['name']));

        return $names;
    }
}
