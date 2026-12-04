<?php

namespace App\Services\Posts;

use App\Models\ChannelConnection;
use App\Models\PostTarget;
use App\Services\Channels\MetaApiException;
use App\Services\Channels\MetaClient;

/**
 * Everything on one of the shop's Instagram accounts or Facebook Pages, a page at a time: what Meta has (posts made in
 * its own apps too), with the ones posted from here marked. A demo account shows what was posted to it from here.
 */
class AccountFeed
{
    public const PER_PAGE = 10;

    public function __construct(private MetaClient $meta, private PostCatalog $catalog) {}

    /**
     * @return array{items: list<array{id: string, caption: string|null, permalink: string|null, imageUrl: string|null, photos: int, video: bool, publishedAt: string|null, likes: int|null, comments: int|null, shares: int|null, fromApp: bool, productId: int|null}>, next: string|null, picture: string|null}
     *
     * @throws MetaApiException
     */
    public function page(ChannelConnection $connection, ?string $after): array
    {
        $page = $this->postsPage($connection, $after);
        // Kept, with the product each shows: buyers who answer, share or link a post are told its price.
        $products = $this->catalog->listed($connection, $page['items']);
        $page['items'] = array_map(fn (array $item): array => $item + ['productId' => $products[$item['id']] ?? null], $page['items']);

        return $page;
    }

    /**
     * @return array{items: list<array{id: string, caption: string|null, permalink: string|null, imageUrl: string|null, photos: int, video: bool, publishedAt: string|null, likes: int|null, comments: int|null, shares: int|null, fromApp: bool}>, next: string|null, picture: string|null}
     *
     * @throws MetaApiException
     */
    private function postsPage(ChannelConnection $connection, ?string $after): array
    {
        if ($connection->is_demo) {
            return $this->demoPage($connection, $after);
        }

        try {
            $page = $this->meta->accountPosts($connection, $after, self::PER_PAGE);
        } catch (MetaApiException $exception) {
            if ($exception->isExpiredLogin()) {
                $connection->markLoginExpired($exception->getMessage());
            }

            throw $exception;
        }

        $madeHere = PostTarget::query()
            ->where('channel_connection_id', $connection->id)
            ->whereIn('external_id', array_column($page['items'], 'id'))
            ->pluck('external_id')
            ->all();

        return [
            'items' => array_map(fn (array $item): array => $item + ['fromApp' => in_array($item['id'], $madeHere, true)], $page['items']),
            'next' => $page['next'],
            // Only with the first page: later pages are added under it.
            'picture' => $after === null ? $this->meta->accountPicture($connection) : null,
        ];
    }

    /**
     * A demo account is not on Meta: its feed is what was posted to it from here, newest first.
     *
     * @return array{items: list<array{id: string, caption: string|null, permalink: string|null, imageUrl: string|null, photos: int, video: bool, publishedAt: string|null, likes: int|null, comments: int|null, shares: int|null, fromApp: bool}>, next: string|null, picture: string|null}
     */
    private function demoPage(ChannelConnection $connection, ?string $after): array
    {
        $offset = max(0, (int) $after);
        $targets = PostTarget::query()
            ->with('post')
            ->where('channel_connection_id', $connection->id)
            ->where('status', PostTarget::PUBLISHED)
            ->latest('published_at')
            ->latest('id')
            ->skip($offset)
            ->take(self::PER_PAGE + 1)
            ->get();

        $items = [];

        foreach ($targets->take(self::PER_PAGE) as $target) {
            $post = $target->post;
            $items[] = [
                'id' => (string) ($target->external_id ?? $target->id),
                'caption' => $post->caption,
                'permalink' => null,
                'imageUrl' => $post->media !== [] ? PostPhotos::signedPath($post, 0, now()->addHour()) : null,
                'photos' => count($post->media),
                'video' => false,
                'publishedAt' => $target->published_at?->toIso8601String(),
                'likes' => null,
                'comments' => null,
                'shares' => null,
                'fromApp' => true,
            ];
        }

        return [
            'items' => $items,
            'next' => $targets->count() > self::PER_PAGE ? (string) ($offset + self::PER_PAGE) : null,
            'picture' => null,
        ];
    }
}
