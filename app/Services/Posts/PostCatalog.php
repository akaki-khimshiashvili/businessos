<?php

namespace App\Services\Posts;

use App\Models\AccountPost;
use App\Models\ChannelConnection;
use App\Models\PostTarget;
use App\Models\Product;
use App\Services\Catalog\ImageFingerprint;
use App\Services\Catalog\ProductPhotoMatcher;
use App\Services\Channels\MetaApiException;
use App\Services\Channels\MetaClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The shop's own posts with the product each one shows, so a buyer who answers a post, shares it, pastes its link or
 * sends a screenshot of it is told that product's price and stock (no AI needed, so it costs nothing).
 *
 * The recent posts of every Instagram account and Facebook Page are brought in every hour. Each is linked to a product:
 * the owner's choice first (never overwritten), then the product it was posted from here, the product named in its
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
    public function sync(ChannelConnection $connection): int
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
        } while ($after !== null && $count < self::MAX_POSTS);

        return $count;
    }

    /**
     * Keeps the posts the Posts page just listed (their pictures are fingerprinted at the next hourly sync) and returns
     * the product each shows, by Meta's id: so the owner can see and set it right away.
     *
     * @param  list<array{id: string, caption: string|null, permalink: string|null, imageUrl: string|null, publishedAt: string|null}>  $items
     * @return array<string, int|null>
     */
    public function listed(ChannelConnection $connection, array $items): array
    {
        $names = $this->productNames();
        $products = [];

        foreach ($items as $item) {
            $products[$item['id']] = $this->remember($connection, $item, $names, withPicture: false)->product_id;
        }

        return $products;
    }

    /**
     * The product of the post a message points at (a story reply, a shared post or reel, a comment): by Meta's id.
     */
    public function productForPost(ChannelConnection $connection, ?string $mediaId, ?string $postId): ?int
    {
        $ids = array_values(array_filter([$mediaId, $postId], fn (?string $id): bool => $id !== null && $id !== ''));

        if ($ids === []) {
            return null;
        }

        $post = AccountPost::query()->where('channel_connection_id', $connection->id)->whereIn('external_id', $ids)->whereNotNull('product_id')->first();

        return $post !== null ? $post->product_id : $this->productPostedHere(PostTarget::query()->where('channel_connection_id', $connection->id)->whereIn('external_id', $ids));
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
            $id = $this->productForLink($url);

            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * The product of the shop's post a screenshot (or a saved copy) of the post shows, when the post's picture clearly
     * is in one of the pictures.
     *
     * @param  list<string>  $pictures
     */
    public function productForPicture(array $pictures): ?int
    {
        $variants = array_merge([], ...array_map(fn (string $bytes): array => $this->fingerprint->variants($bytes), $pictures));

        if ($variants === []) {
            return null;
        }

        // Several posts may show the same product: what counts is the product, so the closest post per product.
        $scores = AccountPost::query()
            ->whereNotNull('image_hash')
            ->whereNotNull('product_id')
            ->get(['product_id', 'image_hash'])
            ->map(fn (AccountPost $post): array => [
                'productId' => (int) $post->product_id,
                'distance' => min(array_map(fn (string $hash): int => $this->fingerprint->distance($hash, (string) $post->image_hash), $variants)),
            ])
            ->sortBy('distance')
            ->unique('productId')
            ->values();

        $best = $scores->first();
        $runnerUp = $scores->get(1);

        if ($best === null || $best['distance'] > ImageFingerprint::MAX_DISTANCE
            || ($runnerUp !== null && $runnerUp['distance'] - $best['distance'] < self::MARGIN)) {
            return null;
        }

        return $best['productId'];
    }

    /**
     * The owner sets (or clears) the product a post shows: kept whatever the automatic checks find later.
     */
    public function choose(AccountPost $post, ?int $productId): void
    {
        $post->update(['product_id' => $productId, 'product_source' => AccountPost::SOURCE_OWNER]);
    }

    /**
     * @param  array{id: string, caption: string|null, permalink: string|null, imageUrl: string|null, publishedAt: string|null}  $item
     * @param  list<array{id: int, name: string}>  $names
     */
    private function remember(ChannelConnection $connection, array $item, array $names, bool $withPicture = true): AccountPost
    {
        $post = AccountPost::query()->firstOrNew(['channel_connection_id' => $connection->id, 'external_id' => $item['id']]);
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

        if ($post->product_source !== AccountPost::SOURCE_OWNER) {
            [$post->product_id, $post->product_source] = $this->productOf($connection, $post, $names);
        }

        $post->save();

        return $post;
    }

    /**
     * What the post shows, by the surest sign: posted here from a product, the product's name in the caption, its photo.
     *
     * @param  list<array{id: int, name: string}>  $names
     * @return array{0: int|null, 1: string|null}
     */
    private function productOf(ChannelConnection $connection, AccountPost $post, array $names): array
    {
        $postedHere = $this->productPostedHere(PostTarget::query()->where('channel_connection_id', $connection->id)->where('external_id', $post->external_id));

        if ($postedHere !== null) {
            return [$postedHere, AccountPost::SOURCE_APP];
        }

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
     * The product a post made here was made from (the posts are this shop's: PostTarget has no shop of its own).
     *
     * @param  Builder<PostTarget>  $targets
     */
    private function productPostedHere(Builder $targets): ?int
    {
        // whereHas applies Post's shop scope: only this shop's posts.
        $target = $targets->whereHas('post')->with('post:id,product_id')->get()->first(fn (PostTarget $target): bool => $target->post?->product_id !== null);

        return $target?->post?->product_id;
    }

    private function productForLink(string $url): ?int
    {
        $shortcode = AccountPost::shortcodeOf($url);

        if ($shortcode !== null) {
            $post = AccountPost::query()->where('shortcode', $shortcode)->whereNotNull('product_id')->first();

            if ($post !== null) {
                return $post->product_id;
            }

            // Posted from here but not brought in yet.
            return $this->productPostedHere(PostTarget::query()->where('permalink', 'like', "%/{$shortcode}/%"));
        }

        if (preg_match('~(?:facebook\.com|fb\.com|fb\.watch)~i', $url) !== 1) {
            return null;
        }

        // Facebook links come in many shapes: the stored link itself, or one with the post's number in it.
        $link = $this->normalized($url);

        return $this->facebookPosts()->first(function (AccountPost $post) use ($link, $url): bool {
            $number = str_contains($post->external_id, '_') ? substr($post->external_id, strpos($post->external_id, '_') + 1) : $post->external_id;

            // The number may be in the query ("permalink.php?story_fbid=…"), so the whole link is searched for it.
            return ($post->permalink !== null && $this->normalized($post->permalink) === $link)
                || preg_match('~(?<!\d)'.preg_quote($number, '~').'(?!\d)~', $url) === 1;
        })?->product_id;
    }

    /**
     * @return Collection<int, AccountPost>
     */
    private function facebookPosts(): Collection
    {
        return AccountPost::query()
            ->whereNotNull('product_id')
            ->whereNull('shortcode')
            ->get(['id', 'external_id', 'permalink', 'product_id']);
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
