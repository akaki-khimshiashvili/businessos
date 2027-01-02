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

    /** Meta pages for reading many posts at once. */
    private const LATEST_PER_PAGE = 25;

    /** How far back the owner's chosen posts are looked for (pages of LATEST_PER_PAGE). */
    private const CHOSEN_MAX_PAGES = 20;

    public function __construct(private MetaClient $meta, private PostCatalog $catalog) {}

    /**
     * @return array{items: list<array{id: string, caption: string|null, permalink: string|null, imageUrl: string|null, imageUrls: list<string>, photos: int, video: bool, publishedAt: string|null, likes: int|null, comments: int|null, shares: int|null, fromApp: bool, productId: int|null, productIds: list<int>, productTags: list<array{productId: int, photo: int}>}>, next: string|null, picture: string|null}
     *
     * @throws MetaApiException
     */
    public function page(ChannelConnection $connection, ?string $after, int $perPage = self::PER_PAGE): array
    {
        $page = $this->postsPage($connection, $after, $perPage);
        // Kept, with the product each shows: buyers who answer, share or link a post are told its price.
        $products = $this->catalog->listed($connection, $page['items']);
        $page['items'] = array_map(function (array $item) use ($products): array {
            $tags = $products[$item['id']] ?? [];
            $ids = array_values(array_unique(array_column($tags, 'productId')));

            return $item + ['productId' => $ids[0] ?? null, 'productIds' => $ids, 'productTags' => $tags];
        }, $page['items']);

        return $page;
    }

    /**
     * The posts the owner picked, in the feed's order (newest first). They were picked from these same pages, so the
     * pages are walked until every one is found; a post deleted since is simply missing.
     *
     * @param  list<string>  $ids
     * @return list<array{id: string, caption: string|null, permalink: string|null, imageUrl: string|null, imageUrls: list<string>, photos: int, video: bool, publishedAt: string|null, likes: int|null, comments: int|null, shares: int|null, fromApp: bool}>
     *
     * @throws MetaApiException
     */
    public function chosen(ChannelConnection $connection, array $ids): array
    {
        $wanted = array_flip($ids);
        $found = [];
        $after = null;
        $pages = 0;

        do {
            $page = $this->postsPage($connection, $after, self::LATEST_PER_PAGE, withPicture: false);

            foreach ($page['items'] as $item) {
                if (isset($wanted[$item['id']])) {
                    $found[] = $item;
                }
            }

            $after = $page['next'];
            $pages++;
        } while ($after !== null && count($found) < count($wanted) && $page['items'] !== [] && $pages < self::CHOSEN_MAX_PAGES);

        return $found;
    }

    /**
     * The account's newest posts, a page after another until there are $limit of them or no more (newest first).
     *
     * @return list<array{id: string, caption: string|null, permalink: string|null, imageUrl: string|null, imageUrls: list<string>, photos: int, video: bool, publishedAt: string|null, likes: int|null, comments: int|null, shares: int|null, fromApp: bool}>
     *
     * @throws MetaApiException
     */
    public function latest(ChannelConnection $connection, int $limit): array
    {
        $items = [];
        $after = null;

        do {
            $page = $this->postsPage($connection, $after, self::LATEST_PER_PAGE, withPicture: false);
            $items = [...$items, ...$page['items']];
            $after = $page['next'];
        } while ($after !== null && count($items) < $limit && $page['items'] !== []);

        return array_slice($items, 0, $limit);
    }

    /**
     * @return array{items: list<array{id: string, caption: string|null, permalink: string|null, imageUrl: string|null, imageUrls: list<string>, photos: int, video: bool, publishedAt: string|null, likes: int|null, comments: int|null, shares: int|null, fromApp: bool}>, next: string|null, picture: string|null}
     *
     * @throws MetaApiException
     */
    private function postsPage(ChannelConnection $connection, ?string $after, int $perPage = self::PER_PAGE, bool $withPicture = true): array
    {
        if ($connection->is_demo) {
            return $this->demoPage($connection, $after);
        }

        try {
            $page = $this->meta->accountPosts($connection, $after, $perPage);
        } catch (MetaApiException $exception) {
            if ($exception->isExpiredLogin()) {
                $connection->markLoginExpired($exception->getMessage());
            }

            throw $exception;
        }

        $madeHere = PostTarget::query()
            ->whereHas('post')
            // An account that was disconnected and connected again is a new connection: its posts are still ours.
            ->where(fn ($query) => $query->where('channel_connection_id', $connection->id)->orWhereNull('channel_connection_id'))
            ->where('provider', $connection->provider)
            ->whereIn('external_id', array_column($page['items'], 'id'))
            ->pluck('external_id')
            ->all();

        return [
            'items' => array_map(fn (array $item): array => $item + ['fromApp' => in_array($item['id'], $madeHere, true)], $page['items']),
            'next' => $page['next'],
            // Only with the first page: later pages are added under it.
            'picture' => $withPicture && $after === null ? $this->meta->accountPicture($connection) : null,
        ];
    }

    /**
     * A demo account is not on Meta: its feed is what was posted to it from here, newest first.
     *
     * @return array{items: list<array{id: string, caption: string|null, permalink: string|null, imageUrl: string|null, imageUrls: list<string>, photos: int, video: bool, publishedAt: string|null, likes: int|null, comments: int|null, shares: int|null, fromApp: bool}>, next: string|null, picture: string|null}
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
                'imageUrls' => array_map(fn (int $index): string => PostPhotos::signedPath($post, $index, now()->addHour()), array_keys($post->media)),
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
