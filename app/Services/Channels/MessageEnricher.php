<?php

namespace App\Services\Channels;

use App\Models\ChannelConnection;
use App\Services\Catalog\ProductPhotoMatcher;
use App\Services\Chat\ChatAnalyzer;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Everything around an imported message, before it is saved (network calls, so outside any transaction):
 *
 * - photos, videos, voice notes and files are downloaded into the shop's private storage (Meta's links expire);
 * - a story, shared post, reel, ad or the post a comment is under gets its caption, link and picture;
 * - the product it is about is worked out: from the photo (fingerprint match) or from the post's caption.
 *
 * Runs in the message's shop. Demo connections (the simulator) pass files already stored, as "local:" links.
 */
class MessageEnricher
{
    private const EXTENSIONS = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/aac' => 'aac',
        'audio/ogg' => 'ogg', 'application/pdf' => 'pdf',
    ];

    public function __construct(private MetaClient $meta, private ProductPhotoMatcher $photos, private ChatAnalyzer $analyzer) {}

    /**
     * @return array{media: list<array{id: string, type: string, path: string|null, mime: string|null}>, context: array<string, mixed>|null, productIds: list<int>, matchedBy: string|null}
     */
    public function enrich(ChannelConnection $connection, IncomingMessage $incoming): array
    {
        $pictures = [];
        $media = [];

        foreach ($incoming->media as $item) {
            $file = $this->fetch($connection, $item['url']);
            $media[] = ['id' => Str::uuid()->toString(), 'type' => $item['type'], ...$this->store($connection, $file)];

            if ($file !== null && in_array($item['type'], ['image', 'sticker'], true)) {
                $pictures[] = $file['bytes'];
            }
        }

        $context = $incoming->context === null ? null : $this->context($connection, $incoming->context, $pictures);
        [$productIds, $matchedBy] = $this->products($pictures, $context['caption'] ?? null, $context['title'] ?? null);

        return ['media' => $media, 'context' => $context, 'productIds' => $productIds, 'matchedBy' => $matchedBy];
    }

    /**
     * Caption, link and a saved copy of the picture of what the message refers to.
     *
     * @param  array<string, mixed>  $context
     * @param  list<string>  $pictures  Collects the picture, for matching
     * @return array<string, mixed>
     */
    private function context(ChannelConnection $connection, array $context, array &$pictures): array
    {
        $info = $connection->is_demo ? null : $this->meta->postInfo($connection, $context['mediaId'] ?? null, $context['postId'] ?? null);
        $imageUrl = $context['url'] ?? $info['imageUrl'] ?? null;
        $file = is_string($imageUrl) ? $this->fetch($connection, $imageUrl) : null;

        if ($file !== null && str_starts_with($file['mime'], 'image/')) {
            $pictures[] = $file['bytes'];
        }

        return array_filter([
            'kind' => $context['kind'],
            'title' => $context['title'] ?? null,
            'caption' => isset($info['caption']) ? mb_strimwidth((string) $info['caption'], 0, 600, '…') : ($context['caption'] ?? null),
            'permalink' => $info['permalink'] ?? null,
            'imagePath' => $file !== null && str_starts_with($file['mime'], 'image/') ? $this->store($connection, $file)['path'] : null,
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

        return $connection->is_demo ? null : $this->meta->download($url);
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
}
