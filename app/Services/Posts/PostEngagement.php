<?php

namespace App\Services\Posts;

use App\Enums\ChannelProvider;
use App\Models\AccountPost;
use App\Models\ChannelConnection;
use App\Models\PostTarget;
use App\Services\Channels\MetaApiException;
use App\Services\Channels\MetaClient;
use Illuminate\Support\Carbon;

/**
 * What can be done with one post on the shop's Instagram account or Facebook Page from here: read and answer its
 * comments, hide and delete them, and change or delete the post, as far as Meta lets an app. A demo account is not on
 * Meta, so its comments are samples kept for a while (DemoComments).
 */
class PostEngagement
{
    public function __construct(private MetaClient $meta, private DemoComments $demo) {}

    /**
     * @return array{media: list<array{type: string, url: string, poster: string|null}>, liked: bool|null, commentsEnabled: bool|null}
     *
     * @throws MetaApiException
     */
    public function details(ChannelConnection $connection, string $postId): array
    {
        return $connection->is_demo ? $this->demo->details($connection, $postId) : $this->meta->postDetails($connection, $postId);
    }

    /**
     * @return array{comments: list<array<string, mixed>>, next: string|null}
     *
     * @throws MetaApiException
     */
    public function comments(ChannelConnection $connection, string $postId, ?string $after = null): array
    {
        return $connection->is_demo
            ? ['comments' => $this->demo->comments($connection, $postId), 'next' => null]
            : $this->meta->postComments($connection, $postId, $after);
    }

    /**
     * A comment under the post, or a reply to one of its comments.
     *
     * @throws MetaApiException
     */
    public function comment(ChannelConnection $connection, string $postId, ?string $commentId, string $text): void
    {
        match (true) {
            $connection->is_demo => $this->demo->add($connection, $postId, $commentId, $text),
            $commentId === null => $this->meta->commentOnPost($connection, $postId, $text),
            default => $this->meta->replyToComment($connection, $commentId, $text),
        };
    }

    /**
     * Who wrote a comment, to send them a direct message; null for the shop's own, or when Meta does not say.
     *
     * @return array{writerId: string, name: string|null, username: string|null, text: string, at: Carbon}|null
     *
     * @throws MetaApiException
     */
    public function writtenBy(ChannelConnection $connection, string $postId, string $commentId): ?array
    {
        return $connection->is_demo ? $this->demo->writtenBy($connection, $postId, $commentId) : $this->meta->commentWriter($connection, $commentId);
    }

    /**
     * Hides or shows a comment, or likes it (Facebook).
     *
     * @throws MetaApiException
     */
    public function changeComment(ChannelConnection $connection, string $postId, string $commentId, ?bool $hidden, ?bool $liked): void
    {
        if ($connection->is_demo) {
            $this->demo->change($connection, $postId, $commentId, array_filter(['hidden' => $hidden, 'liked' => $liked], fn (?bool $value): bool => $value !== null));

            return;
        }

        $this->meta->ensureComment($connection, $commentId);

        if ($hidden !== null) {
            $this->meta->hideComment($connection, $commentId, $hidden);
        }

        if ($liked !== null && $connection->provider === ChannelProvider::Facebook) {
            $this->meta->like($connection, $commentId, $liked);
        }
    }

    /**
     * @throws MetaApiException
     */
    public function deleteComment(ChannelConnection $connection, string $postId, string $commentId): void
    {
        if ($connection->is_demo) {
            $this->demo->delete($connection, $postId, $commentId);

            return;
        }

        $this->meta->ensureComment($connection, $commentId);
        $this->meta->deleteObject($connection, $commentId);
    }

    /**
     * Likes the post (Facebook), turns its comments on or off (Instagram), or changes its text (a Page post made here).
     *
     * @param  array{liked?: bool, commentsEnabled?: bool, caption?: string}  $changes
     *
     * @throws MetaApiException
     */
    public function changePost(ChannelConnection $connection, string $postId, array $changes): void
    {
        $facebook = $connection->provider === ChannelProvider::Facebook;

        if (isset($changes['caption'])) {
            $target = $this->madeHere($connection, $postId);
            abort_unless($facebook && $target !== null, 403);

            if (! $connection->is_demo) {
                $this->meta->editPostText($connection, $postId, $changes['caption']);
            }

            $target->post?->update(['caption' => $changes['caption']]);
            AccountPost::query()->where('channel_connection_id', $connection->id)->where('external_id', $postId)->update(['caption' => $changes['caption']]);
        }

        if ($connection->is_demo) {
            $this->demo->changePost($connection, $postId, array_intersect_key($changes, ['liked' => true, 'commentsEnabled' => true]));

            return;
        }

        if (isset($changes['liked']) && $facebook) {
            $this->meta->like($connection, $postId, $changes['liked']);
        }

        if (isset($changes['commentsEnabled']) && ! $facebook) {
            $this->meta->setCommentsEnabled($connection, $postId, $changes['commentsEnabled']);
        }
    }

    /**
     * Removes the post from Instagram or Facebook itself.
     *
     * @throws MetaApiException
     */
    public function deletePost(ChannelConnection $connection, string $postId): void
    {
        if ($connection->is_demo) {
            // A demo feed is what was posted from here, so taking that off is the delete.
            $this->madeHere($connection, $postId)?->delete();
        } else {
            $this->meta->deleteObject($connection, $postId);
        }

        AccountPost::query()->where('channel_connection_id', $connection->id)->where('external_id', $postId)->delete();
    }

    private function madeHere(ChannelConnection $connection, string $postId): ?PostTarget
    {
        // whereHas applies Post's shop scope; a demo post without Meta's id goes by its own.
        return PostTarget::query()->whereHas('post')->with('post')
            // Made before the account was disconnected and connected again: still ours (Meta's ids are unique).
            ->where(fn ($query) => $query->where('channel_connection_id', $connection->id)->when(! $connection->is_demo, fn ($real) => $real->orWhereNull('channel_connection_id')))
            ->where('provider', $connection->provider)
            ->where(fn ($query) => $query->where('external_id', $postId)->when(
                $connection->is_demo && ctype_digit($postId),
                fn ($demo) => $demo->orWhere(fn ($own) => $own->whereNull('external_id')->whereKey((int) $postId)),
            ))
            ->first();
    }
}
