<?php

namespace App\Services\Posts;

use App\Enums\ChannelProvider;
use App\Models\ChannelConnection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A demo account's post is not on Meta: two sample comments stand in, so answering, hiding and deleting can be tried.
 * Changes are kept for a month.
 */
class DemoComments
{
    /**
     * @return array{media: list<array{type: string, url: string, poster: string|null}>, liked: bool|null, commentsEnabled: bool|null}
     */
    public function details(ChannelConnection $connection, string $postId): array
    {
        $state = $this->state($connection, $postId);
        $facebook = $connection->provider === ChannelProvider::Facebook;

        // No media of its own: the feed's photos are shown.
        return ['media' => [], 'liked' => $facebook ? $state['liked'] : null, 'commentsEnabled' => $facebook ? null : $state['commentsEnabled']];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function comments(ChannelConnection $connection, string $postId): array
    {
        return $this->state($connection, $postId)['comments'];
    }

    /**
     * @return array{writerId: string, name: string|null, username: string|null, text: string, at: Carbon}|null
     */
    public function writtenBy(ChannelConnection $connection, string $postId, string $commentId): ?array
    {
        $comments = $this->comments($connection, $postId);
        $comment = collect([...$comments, ...array_merge([], ...array_column($comments, 'replies'))])->firstWhere('id', $commentId);

        return $comment === null || $comment['own'] ? null : [
            'writerId' => 'demo-'.$comment['author'], 'name' => null, 'username' => $comment['author'], 'text' => $comment['text'], 'at' => Carbon::parse($comment['time']),
        ];
    }

    public function add(ChannelConnection $connection, string $postId, ?string $parentId, string $text): void
    {
        $state = $this->state($connection, $postId);
        $comment = $this->make($connection, $connection->username ?? $connection->name, $text, own: true);

        if ($parentId === null) {
            array_unshift($state['comments'], $comment);
        } else {
            foreach ($state['comments'] as &$parent) {
                if ($parent['id'] === $parentId) {
                    $parent['replies'][] = $comment;
                }
            }
        }

        $this->keep($connection, $postId, $state);
    }

    /**
     * @param  array<string, bool>  $changes
     */
    public function change(ChannelConnection $connection, string $postId, string $commentId, array $changes): void
    {
        $this->rewrite($connection, $postId, fn (array $comment): array => $comment['id'] === $commentId ? [...$comment, ...$changes] : $comment);
    }

    public function delete(ChannelConnection $connection, string $postId, string $commentId): void
    {
        $this->rewrite($connection, $postId, fn (array $comment): ?array => $comment['id'] === $commentId ? null : $comment);
    }

    /**
     * @param  array<string, bool>  $changes
     */
    public function changePost(ChannelConnection $connection, string $postId, array $changes): void
    {
        $this->keep($connection, $postId, [...$this->state($connection, $postId), ...$changes]);
    }

    /**
     * Applies a change to every comment and reply; null takes one out.
     *
     * @param  callable(array<string, mixed>): (array<string, mixed>|null)  $change
     */
    private function rewrite(ChannelConnection $connection, string $postId, callable $change): void
    {
        $walk = function (array $comments) use (&$walk, $change): array {
            $kept = [];

            foreach ($comments as $comment) {
                $comment = $change($comment);

                if ($comment !== null) {
                    $comment['replies'] = $walk($comment['replies']);
                    $kept[] = $comment;
                }
            }

            return $kept;
        };

        $state = $this->state($connection, $postId);
        $state['comments'] = $walk($state['comments']);
        $this->keep($connection, $postId, $state);
    }

    /**
     * @return array{liked: bool, commentsEnabled: bool, comments: list<array<string, mixed>>}
     */
    private function state(ChannelConnection $connection, string $postId): array
    {
        $state = Cache::remember($this->key($connection, $postId), now()->addMonth(), fn (): array => [
            'liked' => false,
            'commentsEnabled' => true,
            'comments' => [
                $this->make($connection, 'nino.k', 'რა ღირს? 😍'),
                $this->make($connection, 'mariam_t', 'ბათუმში აგზავნით?'),
            ],
        ]);

        // Samples stay recent, or writing to their authors could not be tried (Meta allows it for 7 days).
        if (array_any($state['comments'], fn (array $comment): bool => ! $comment['own'] && $this->isOld($comment))) {
            $state['comments'] = array_map(fn (array $comment): array => ! $comment['own'] && $this->isOld($comment)
                ? [...$comment, 'time' => now()->subHours(2)->toIso8601String()]
                : $comment, $state['comments']);
            $this->keep($connection, $postId, $state);
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $comment
     */
    private function isOld(array $comment): bool
    {
        return Carbon::parse($comment['time'])->lt(now()->subDays(5));
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function keep(ChannelConnection $connection, string $postId, array $state): void
    {
        Cache::put($this->key($connection, $postId), $state, now()->addMonth());
    }

    private function key(ChannelConnection $connection, string $postId): string
    {
        return "demo.post-comments.{$connection->id}.{$postId}";
    }

    /**
     * @return array<string, mixed>
     */
    private function make(ChannelConnection $connection, string $author, string $text, bool $own = false): array
    {
        return [
            'id' => 'demo-'.Str::random(12),
            'author' => $author,
            'avatar' => null,
            'text' => $text,
            'time' => now()->toIso8601String(),
            'likes' => 0,
            'liked' => $connection->provider === ChannelProvider::Facebook ? false : null,
            'hidden' => false,
            'own' => $own,
            'replies' => [],
        ];
    }
}
