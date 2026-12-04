<?php

namespace App\Services\Posts;

use App\Enums\ChannelProvider;
use App\Models\ChannelConnection;
use App\Models\PostTarget;
use App\Services\Channels\MetaApiException;
use App\Services\Channels\MetaClient;
use Illuminate\Support\Facades\Cache;

/**
 * How one post on the shop's Instagram account or Facebook Page did: how many people saw it, how often, what they did
 * with it (likes, comments, shares, saves, clicks, profile visits, follows), and the product it shows when it was
 * posted from here. Meta's numbers are kept a few minutes; a demo account gets steady made-up numbers.
 */
class PostStats
{
    /** How long Meta's numbers for a post are kept before asking again. */
    private const CACHE_MINUTES = 10;

    public function __construct(private MetaClient $meta) {}

    /**
     * @return array{stats: array<string, int|null>, clicks: array<string, int>|null, reactions: array<string, int>|null, product: array{id: int, name: string, url: string}|null, demo: bool}
     *
     * @throws MetaApiException
     */
    public function for(ChannelConnection $connection, string $postId): array
    {
        $metrics = $connection->is_demo
            ? $this->demoMetrics($connection, $postId)
            : Cache::remember("meta.post-insights.{$connection->id}.{$postId}", now()->addMinutes(self::CACHE_MINUTES), fn (): array => $this->fetch($connection, $postId));

        return [
            ...($connection->provider === ChannelProvider::Instagram ? $this->instagram($metrics) : $this->facebook($metrics)),
            'product' => $this->product($connection, $postId),
            'demo' => $connection->is_demo,
        ];
    }

    /**
     * @return array<string, int|array<string, int>>
     *
     * @throws MetaApiException
     */
    private function fetch(ChannelConnection $connection, string $postId): array
    {
        try {
            return $this->meta->postInsights($connection, $postId);
        } catch (MetaApiException $exception) {
            if ($exception->isExpiredLogin()) {
                $connection->markLoginExpired($exception->getMessage());
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, int|array<string, int>>  $metrics
     * @return array{stats: array<string, int|null>, clicks: null, reactions: null}
     */
    private function instagram(array $metrics): array
    {
        $number = fn (string $name): ?int => is_int($metrics[$name] ?? null) ? $metrics[$name] : null;
        $watchMs = $number('ig_reels_avg_watch_time');

        return [
            'stats' => [
                'reach' => $number('reach'),
                'views' => $number('views'),
                'likes' => $number('likes'),
                'comments' => $number('comments'),
                'shares' => $number('shares'),
                'saves' => $number('saved'),
                'interactions' => $number('total_interactions'),
                'clicks' => null,
                'profileVisits' => $number('profile_visits'),
                'follows' => $number('follows'),
                'avgWatchSeconds' => $watchMs !== null ? (int) round($watchMs / 1000) : null,
            ],
            'clicks' => null,
            'reactions' => null,
        ];
    }

    /**
     * Facebook has no comment or share counts among a post's insights: the page adds them from the post itself.
     *
     * @param  array<string, int|array<string, int>>  $metrics
     * @return array{stats: array<string, int|null>, clicks: array<string, int>|null, reactions: array<string, int>|null}
     */
    private function facebook(array $metrics): array
    {
        $number = fn (string $name): ?int => is_int($metrics[$name] ?? null) ? $metrics[$name] : null;
        $reactions = is_array($metrics['post_reactions_by_type_total'] ?? null) ? array_filter($metrics['post_reactions_by_type_total']) : null;
        $clicks = is_array($metrics['post_clicks_by_type'] ?? null) ? array_filter($metrics['post_clicks_by_type']) : null;

        return [
            'stats' => [
                'reach' => $number('post_total_media_view_unique'),
                'views' => $number('post_media_view'),
                'likes' => $reactions !== null ? array_sum($reactions) : null,
                'comments' => null,
                'shares' => null,
                'saves' => null,
                'interactions' => null,
                'clicks' => $number('post_clicks'),
                'profileVisits' => null,
                'follows' => null,
                'avgWatchSeconds' => ($ms = $number('post_video_avg_time_watched')) !== null ? (int) round($ms / 1000) : null,
            ],
            'clicks' => $clicks !== null && $clicks !== [] ? $clicks : null,
            'reactions' => $reactions !== null && $reactions !== [] ? $reactions : null,
        ];
    }

    /**
     * The product a post shows, when it was posted from here with one.
     *
     * @return array{id: int, name: string, url: string}|null
     */
    private function product(ChannelConnection $connection, string $postId): ?array
    {
        $target = PostTarget::query()
            ->with('post.product:id,name')
            ->where('channel_connection_id', $connection->id)
            ->where(fn ($query) => $query->where('external_id', $postId)->orWhere('id', ctype_digit($postId) ? (int) $postId : 0))
            ->first();
        $product = $target?->post?->product;

        return $product !== null ? ['id' => $product->id, 'name' => $product->name, 'url' => route('products.edit', $product->id)] : null;
    }

    /**
     * Steady made-up numbers for a demo account's post, so the stats can be tried without Meta.
     *
     * @return array<string, int|array<string, int>>
     */
    private function demoMetrics(ChannelConnection $connection, string $postId): array
    {
        mt_srand(crc32($connection->id.':'.$postId));
        $reach = mt_rand(400, 4000);
        $likes = (int) round($reach * mt_rand(3, 9) / 100);
        $comments = (int) round($likes * mt_rand(5, 20) / 100);
        $shares = (int) round($likes * mt_rand(2, 10) / 100);
        $saves = (int) round($likes * mt_rand(5, 25) / 100);
        $clicks = (int) round($reach * mt_rand(1, 5) / 100);
        $metrics = $connection->provider === ChannelProvider::Instagram
            ? [
                'reach' => $reach,
                'views' => (int) round($reach * mt_rand(120, 180) / 100),
                'likes' => $likes,
                'comments' => $comments,
                'shares' => $shares,
                'saved' => $saves,
                'total_interactions' => $likes + $comments + $shares + $saves,
                'profile_visits' => (int) round($reach * mt_rand(1, 4) / 100),
                'follows' => mt_rand(0, 12),
            ]
            : [
                'post_total_media_view_unique' => $reach,
                'post_media_view' => (int) round($reach * mt_rand(120, 180) / 100),
                'post_clicks' => $clicks,
                'post_clicks_by_type' => ['photo view' => (int) round($clicks * 0.6), 'link clicks' => (int) round($clicks * 0.15), 'other clicks' => $clicks - (int) round($clicks * 0.6) - (int) round($clicks * 0.15)],
                'post_reactions_by_type_total' => ['like' => (int) round($likes * 0.8), 'love' => $likes - (int) round($likes * 0.8)],
            ];
        mt_srand();

        return $metrics;
    }
}
