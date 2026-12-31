<?php

namespace App\Services\Channels;

use App\Enums\ChannelProvider;
use App\Models\AccountPost;
use App\Models\ChannelConnection;
use App\Models\Product;
use App\Services\Catalog\ProductPhotoMatcher;
use App\Services\Catalog\ProductPhotoReader;
use App\Services\Catalog\VideoFrames;
use App\Services\Chat\ChatAnalyzer;
use App\Services\Posts\PostCatalog;
use App\Services\Posts\PostReader;
use App\Services\Website\StorefrontLinks;
use App\Support\AtomicLimit;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Everything around an imported message, before it is saved (network calls, so outside any transaction):
 *
 * - photos, videos, voice notes and files are downloaded into the shop's private storage (Meta's links expire);
 * - photos, screenshots and the first seconds of videos and shared reels are compared with the product photos;
 * - a story, shared post, reel, ad or the post a comment is under gets its caption, link and picture, and so does one
 *   of the business's own posts whose link was pasted; when it is the business's own, Claude also reads what its picture
 *   shows and says (PostReader), so the assistant can answer questions about the post. Another page's post, reel or story
 *   is marked "foreign": the assistant never answers about it, the chat goes to a person;
 * - the product it is about is worked out: from a link to the shop's website, one of the shop's own posts (answered,
 *   shared, linked or screenshotted: see PostCatalog), the photo (fingerprint match) or the post's caption;
 * - a buyer's photo none of that recognised is looked at by Claude (ProductPhotoReader): what it shows, and the product.
 *   Videos are matched against the product photos only (free): every product their frames show.
 *
 * Runs in the message's shop. Demo connections (the simulator) pass files already stored, as "local:" links.
 */
class MessageEnricher
{
    /** Paid looks at unrecognised photos in 24 hours; past these a photo stays unrecognised and the buyer is asked which item it is. */
    private const PHOTO_READS_PER_BUYER = 30;

    private const PHOTO_READS_PER_SHOP = 300;

    private const EXTENSIONS = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/aac' => 'aac',
        'audio/ogg' => 'ogg', 'application/pdf' => 'pdf',
    ];

    public function __construct(private MetaClient $meta, private ProductPhotoMatcher $photos, private ChatAnalyzer $analyzer, private VideoFrames $videos, private StorefrontLinks $links, private ProductPhotoReader $reader, private PostCatalog $posts, private PostReader $postReader) {}

    /**
     * @param  bool  $readPosts  Whether Claude may look at the business's own post the message is about (not for a clinic's patient who has not agreed to AI)
     * @return array{media: list<array{id: string, type: string, path: string|null, mime: string|null}>, context: array<string, mixed>|null, productIds: list<int>, matchedBy: string|null, seen: string|null, seenItems: list<array{description: string, productId: int|null}>}
     */
    public function enrich(ChannelConnection $connection, IncomingMessage $incoming, bool $readPosts = true): array
    {
        $pictures = [];
        $frames = [];
        $media = [];
        // A clinic or responder has no products to recognise: files are only saved, nothing is matched or looked at.
        $isClinic = app(CurrentShop::class)->get()?->isShop() === false;

        foreach ($incoming->media as $item) {
            $file = $this->fetch($connection, $item['url']);
            $media[] = ['id' => Str::uuid()->toString(), 'type' => $item['type'], ...$this->store($connection, $file)];

            if ($file !== null && in_array($item['type'], ['image', 'sticker'], true)) {
                $pictures[] = $file['bytes'];
            } elseif ($file !== null && $item['type'] === 'video' && ! $isClinic) {
                // A screen recording of a post, or a video of the item (or of several): frames from its whole length.
                $videoFrames = $this->videos->of($file['bytes']);
                array_push($pictures, ...$videoFrames);
                $frames = $frames === [] ? $videoFrames : $frames;
            }
        }

        $context = $incoming->context === null
            ? $this->linkedPost($incoming, $pictures, $frames, $readPosts)
            : $this->context($connection, $incoming->context, $pictures, $frames, $readPosts);

        if ($isClinic) {
            return ['media' => $media, 'context' => $context, 'productIds' => [], 'matchedBy' => null, 'seen' => null, 'seenItems' => []];
        }

        // A link copied from the shop's website names the product exactly; so does one of the shop's own posts (the one
        // answered, shared or commented on, or its link). Otherwise photos and the post's caption.
        $linked = $this->links->productIds($incoming->text);
        $fromPost = $linked === [] ? $this->productsFromPosts($connection, $context, $incoming->text) : [];

        if ($linked !== []) {
            [$productIds, $matchedBy] = [$linked, 'website'];
        } elseif ($fromPost !== []) {
            [$productIds, $matchedBy] = [$fromPost, 'post'];
        } else {
            [$productIds, $matchedBy] = $this->products($pictures, $context['caption'] ?? null, $context['title'] ?? null);

            // A screenshot of one of the shop's posts (its picture need not be a product photo).
            $postProducts = $productIds === [] && $pictures !== [] ? $this->posts->productsForPicture($pictures) : [];

            if ($postProducts !== []) {
                [$productIds, $matchedBy, $fromPost] = [$postProducts, 'post', $postProducts];
            }
        }

        $seen = null;
        // A post showing several products: they are listed, so the buyer is asked which one they mean.
        $seenItems = count($fromPost) > 1 ? $this->listed($fromPost) : [];

        if (! $incoming->fromShop && $linked === [] && $fromPost === []) {
            if ($frames !== []) {
                // Videos are only matched against the product photos, frame by frame (free; Claude never watches them).
                // A video going through several products lists them all, so the buyer is asked which one; a video
                // nothing matches gets the buyer asked for the product's name or a screenshot.
                $shown = $this->productsInFrames($frames);

                if ($shown !== []) {
                    $productIds = array_column($shown, 'productId');
                    $matchedBy = 'video';
                    $seenItems = count($shown) > 1 ? $shown : [];
                }
            } elseif ($productIds === [] && $pictures !== [] && $this->mayLookAtPhoto($connection, $incoming)) {
                // Nothing recognised a buyer's picture: Claude looks at it (a screenshot, a photo of the item, another shop's post).
                ['productIds' => $productIds, 'seen' => $seen, 'items' => $seenItems] = $this->reader->read($pictures, $incoming->text);
                $matchedBy = $productIds === [] ? null : 'photo';
            }
        }

        return ['media' => $media, 'context' => $context, 'productIds' => $productIds, 'matchedBy' => $matchedBy, 'seen' => $seen, 'seenItems' => $seenItems];
    }

    /**
     * The products of the shop's own posts the message points at: the post a story reply, share or comment is about,
     * and posts whose links were pasted.
     *
     * @param  array<string, mixed>|null  $context
     * @return list<int>
     */
    private function productsFromPosts(ChannelConnection $connection, ?array $context, string $text): array
    {
        $answered = $context === null ? [] : $this->posts->productsForPost(
            $connection,
            is_string($context['mediaId'] ?? null) ? $context['mediaId'] : null,
            is_string($context['postId'] ?? null) ? $context['postId'] : null,
        );
        $linked = $this->posts->productsForLinks(implode(' ', array_filter([$text, is_string($context['permalink'] ?? null) ? $context['permalink'] : null])));

        return array_values(array_unique([...$answered, ...$linked]));
    }

    /**
     * @param  list<int>  $productIds
     * @return list<array{description: string, productId: int}>
     */
    private function listed(array $productIds): array
    {
        $names = Product::query()->whereKey($productIds)->pluck('name', 'id');

        return array_values(array_map(
            fn (int $id): array => ['description' => (string) $names[$id], 'productId' => $id],
            array_filter($productIds, fn (int $id): bool => isset($names[$id])),
        ));
    }

    /**
     * The different products a video's frames show, in the order they appear (each frame must clearly match one).
     *
     * @param  list<string>  $frames
     * @return list<array{description: string, productId: int}>
     */
    private function productsInFrames(array $frames): array
    {
        $shown = [];

        foreach ($frames as $frame) {
            $product = $this->photos->match($frame);

            if ($product !== null && ! isset($shown[$product->id])) {
                $shown[$product->id] = ['description' => $product->name, 'productId' => $product->id];
            }
        }

        return array_values($shown);
    }

    /**
     * One of the business's own posts, when the message is only words with its link in them ("until when? <link>").
     *
     * @param  list<string>  $pictures
     * @param  list<string>  $frames
     * @return array<string, mixed>|null
     */
    private function linkedPost(IncomingMessage $incoming, array &$pictures, array &$frames, bool $readPosts): ?array
    {
        if ($incoming->fromShop || ! str_contains($incoming->text, '://')) {
            return null;
        }

        $post = $this->posts->ownPost(new ChannelConnection, null, null, $incoming->text);

        if ($post === null) {
            // A link to a post that is none of the business's: somebody else's.
            return preg_match('~https?://(?:www\.|m\.|web\.)?(?:instagram\.com/(?:[\w.]+/)?(?:p|reel|reels|tv)/|facebook\.com/(?:[^\s/]+/(?:posts|videos)/|permalink\.php|reel/|share/[prv]/)|fb\.watch/)[^\s]*~i', $incoming->text, $link) === 1
                ? ['kind' => 'post_share', 'permalink' => $link[0], 'foreign' => true]
                : null;
        }

        // Asked of the account the post is on: an Instagram link may be pasted into Messenger.
        $owner = $post->channelConnection;
        $isFacebook = $owner->provider === ChannelProvider::Facebook;

        return $this->context($owner, [
            'kind' => 'post_share',
            'permalink' => $post->permalink,
            'mediaId' => $isFacebook ? null : $post->external_id,
            'postId' => $isFacebook ? $post->external_id : null,
        ], $pictures, $frames, $readPosts);
    }

    /**
     * Caption, link and a saved copy of the picture of what the message refers to.
     *
     * @param  array<string, mixed>  $context
     * @param  list<string>  $pictures  Collects the picture, for matching
     * @param  list<string>  $frames  Collects a shared reel's frames, for Claude to watch (unless the buyer sent a video too)
     * @return array<string, mixed>
     */
    private function context(ChannelConnection $connection, array $context, array &$pictures, array &$frames, bool $readPosts): array
    {
        $info = $connection->is_demo ? null : $this->meta->postInfo($connection, $context['mediaId'] ?? null, $context['postId'] ?? null);
        $file = is_string($context['url'] ?? null) ? $this->fetch($connection, $context['url']) : null;
        $shown = [];

        // A shared reel links to its video: its frames are what it shows, and the first one stands for it in the chat.
        if ($file !== null && str_starts_with($file['mime'], 'video/')) {
            $reelFrames = $this->videos->of($file['bytes']);
            array_push($pictures, ...$reelFrames);
            $shown = $reelFrames;
            $frames = $frames === [] ? $reelFrames : $frames;
            $file = $reelFrames === [] ? null : ['bytes' => $reelFrames[0], 'mime' => 'image/jpeg'];
        } elseif ($file !== null && str_starts_with($file['mime'], 'image/')) {
            $pictures[] = $file['bytes'];
            $shown = [$file['bytes']];
        } else {
            $file = null;
        }

        // No picture from the link (gone, or a page): the post's own picture or thumbnail, when Meta shares it.
        if ($file === null && is_string($info['imageUrl'] ?? null)) {
            $file = $this->fetch($connection, $info['imageUrl']);
            $file = $file !== null && str_starts_with($file['mime'], 'image/') ? $file : null;

            if ($file !== null) {
                $pictures[] = $file['bytes'];
                $shown = [$file['bytes']];
            }
        }

        $mediaId = is_string($context['mediaId'] ?? null) ? $context['mediaId'] : null;
        $postId = is_string($context['postId'] ?? null) ? $context['postId'] : null;
        $find = fn (): ?AccountPost => $this->posts->ownPost($connection, $mediaId, $postId, (string) ($context['permalink'] ?? ''), $shown);
        $isShare = in_array($context['kind'], ['post_share', 'reel_share'], true);
        $post = $context['kind'] === 'story_mention' ? null : $find();

        if ($post === null && $isShare && array_filter($info ?? []) === [] && $this->posts->catchUp($connection)) {
            $post = $find();
        }

        // Meta only shows an account its own posts, so a post it described is the business's too. A story mention is
        // somebody else's story, and so is a shared post that is none of the above.
        $own = $context['kind'] !== 'story_mention'
            && ($post !== null || array_filter($info ?? []) !== [] || in_array($context['kind'], ['story_reply', 'comment', 'ad', 'post'], true));
        $caption = $info['caption'] ?? $post?->caption;
        $shows = $own && $readPosts ? $this->postReader->read($post?->channelConnection ?? $connection, $post?->external_id ?? $mediaId ?? $postId, $shown) : null;

        return array_filter([
            'kind' => $context['kind'],
            'title' => $context['title'] ?? null,
            'caption' => $caption !== null ? mb_strimwidth((string) $caption, 0, $own ? 1500 : 600, '…') : ($context['caption'] ?? null),
            'own' => $own ?: null,
            'foreign' => (! $own && ! $connection->is_demo && ($isShare || $context['kind'] === 'story_mention')) ?: null,
            'shows' => $shows,
            'permalink' => $info['permalink'] ?? $post?->permalink ?? $context['permalink'] ?? null,
            'imagePath' => $file !== null ? $this->store($connection, $file)['path'] : null,
            'mediaId' => $context['mediaId'] ?? null,
            'postId' => $context['postId'] ?? null,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * The product(s) the message is about: a photo that matches a product photo wins; otherwise products named in the post.
     *
     * @param  list<string>  $pictures
     * @return array{0: list<int>, 1: string|null}
     */
    private function products(array $pictures, ?string $caption, ?string $title): array
    {
        foreach ($pictures as $bytes) {
            $product = $this->photos->match($bytes);

            if ($product !== null) {
                return [[$product->id], 'photo'];
            }
        }

        $text = trim(implode("\n", array_filter([$title, $caption])));

        if ($text === '') {
            return [[], null];
        }

        $ids = array_values(array_unique(array_filter(array_column(
            $this->analyzer->analyzeMessages([['author' => null, 'fromShop' => false, 'text' => $text, 'time' => null]])->items,
            'productId',
        ))));

        return [$ids, $ids === [] ? null : 'post'];
    }

    /**
     * @return array{bytes: string, mime: string}|null
     */
    private function fetch(ChannelConnection $connection, string $url): ?array
    {
        // The simulator stores its files itself and links to them.
        if (str_starts_with($url, 'local:')) {
            $path = substr($url, 6);
            $disk = Storage::disk(config('filesystems.default'));

            return $connection->is_demo && $disk->exists($path) ? ['bytes' => (string) $disk->get($path), 'mime' => (string) $disk->mimeType($path)] : null;
        }

        if ($connection->is_demo) {
            return null;
        }

        // WhatsApp gives a media id: its link opens only with the account's token.
        return str_starts_with($url, 'whatsapp-media:')
            ? $this->meta->downloadWhatsappMedia($connection, substr($url, strlen('whatsapp-media:')))
            : $this->meta->download($url);
    }

    /**
     * @param  array{bytes: string, mime: string}|null  $file
     * @return array{path: string|null, mime: string|null}
     */
    private function store(ChannelConnection $connection, ?array $file): array
    {
        if ($file === null) {
            return ['path' => null, 'mime' => null];
        }

        $path = 'chat-media/'.$connection->shop_id.'/'.Str::uuid()->toString().'.'.(self::EXTENSIONS[$file['mime']] ?? 'bin');
        Storage::disk(config('filesystems.default'))->put($path, $file['bytes'], ['visibility' => 'private']);

        return ['path' => $path, 'mime' => $file['mime']];
    }

    /**
     * Each look costs money and anyone can send photos, so they are counted per buyer and per shop.
     */
    private function mayLookAtPhoto(ChannelConnection $connection, IncomingMessage $incoming): bool
    {
        $buyer = "photo-reads:{$connection->shop_id}:{$incoming->provider->value}:{$incoming->buyerId}";

        if (! AtomicLimit::take($buyer, self::PHOTO_READS_PER_BUYER, 86400)) {
            return false;
        }

        if (! AtomicLimit::take("photo-reads:{$connection->shop_id}", self::PHOTO_READS_PER_SHOP, 86400)) {
            AtomicLimit::giveBack($buyer, self::PHOTO_READS_PER_BUYER, 86400);

            return false;
        }

        return true;
    }
}
