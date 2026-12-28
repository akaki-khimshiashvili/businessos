<?php

namespace App\Services\Comments;

use App\Enums\ChannelProvider;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\CommentMessage;
use App\Models\User;
use App\Services\Channels\ChannelMessageIngestor;
use App\Services\Channels\ChannelReplySender;
use App\Services\Channels\IncomingMessage;
use App\Services\Channels\MetaApiException;
use App\Services\Posts\PostEngagement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Direct messages to people who commented, from the post on the Posts page: who already got one, and sending one by hand.
 */
class CommentMessenger
{
    /** A direct message was sent. */
    public const SENT = 'sent';

    /** Not yet, and it still can be. */
    public const OPEN = 'open';

    /** Never, and Meta no longer allows it (7 days). */
    public const LATE = 'late';

    public function __construct(private PostEngagement $engagement, private ChannelMessageIngestor $ingestor, private ChannelReplySender $sender) {}

    /**
     * Adds "dm" to each comment and reply; null on the shop's own.
     *
     * @param  list<array<string, mixed>>  $comments
     * @return list<array<string, mixed>>
     */
    public function mark(ChannelConnection $connection, array $comments): array
    {
        $ids = array_map('strval', array_merge(array_column($comments, 'id'), ...array_map(fn (array $comment): array => array_column($comment['replies'], 'id'), $comments)));
        $known = CommentMessage::query()->where('channel_connection_id', $connection->id)->whereIn('comment_id', $ids)
            // Not the whole thread: only what decides whether they can be written to.
            ->with('conversation:id,shop_id,channel,channel_connection_id,last_buyer_message_at,ad_started_at,pending_comment')
            ->get()->keyBy('comment_id');

        $mark = function (array $comment) use (&$mark, $known): array {
            $row = $known->get($comment['id']);

            return [
                ...$comment,
                'replies' => array_map($mark, $comment['replies']),
                'dm' => $comment['own'] ? null : [
                    'state' => match (true) {
                        $row?->messaged_at !== null => self::SENT,
                        $this->inTime($comment['time']) || ($row?->conversation !== null && $this->windowOpen($row->conversation)) => self::OPEN,
                        default => self::LATE,
                    },
                    'at' => $row?->messaged_at?->toIso8601String(),
                    'automatic' => $row !== null && $row->by_assistant,
                    'chat' => $row?->conversation?->id,
                ],
            ];
        };

        return array_map($mark, $comments);
    }

    /**
     * @throws MetaApiException
     * @throws ValidationException
     */
    public function send(ChannelConnection $connection, string $postId, string $commentId, string $text, User $sender): void
    {
        $row = $this->known($connection, $commentId);

        // Its chat was deleted since.
        if ($row !== null && $row->conversation === null && $row->messaged_at !== null) {
            $this->refuse(__('This person already got a message for this comment. Meta allows the next one when they write back.'));
        }

        $conversation = $row->conversation ?? $this->bringIn($connection, $postId, $commentId);

        // The same lock as the automatic answer: the person is not written to twice at once.
        $sent = Cache::lock('answer-comment:'.$conversation->id, 90)->get(function () use ($connection, $commentId, $text, $sender, $conversation): bool {
            $conversation->refresh()->load('channelConnection');
            $row = $this->known($connection, $commentId);

            if (! $this->windowOpen($conversation)) {
                $at = $this->writtenAt($conversation, $commentId);

                if ($row?->messaged_at !== null) {
                    $this->refuse(__('This person already got a message for this comment. Meta allows the next one when they write back.'));
                }

                if (! $this->inTime($at->toIso8601String())) {
                    $this->refuse(__('Meta allows a message only within 7 days of the comment.'));
                }

                // They may have commented again since: this is the comment that is answered.
                $conversation->pending_comment = ['id' => $commentId, 'at' => $at->toIso8601String()];
                $conversation->save();
            }

            $this->sender->send($conversation, $text, $sender);

            return true;
        });

        if ($sent !== true) {
            $this->refuse(__('This comment is being answered automatically right now. Try again in a moment.'));
        }
    }

    private function refuse(string $why): never
    {
        throw ValidationException::withMessages(['message' => $why]);
    }

    private function writtenAt(ChatConversation $conversation, string $commentId): Carbon
    {
        $message = collect($conversation->messages)->firstWhere('mid', 'comment_'.$commentId);

        return Carbon::parse($message['at'] ?? $conversation->pending_comment['at'] ?? now());
    }

    /**
     * A comment that never reached us (written before the account was connected): its chat is made now, quietly.
     *
     * @throws MetaApiException
     * @throws ValidationException
     */
    private function bringIn(ChannelConnection $connection, string $postId, string $commentId): ChatConversation
    {
        $comment = $this->engagement->writtenBy($connection, $postId, $commentId);

        if ($comment === null) {
            $this->refuse(__('Meta does not say who wrote this comment, so a message cannot be sent. You can still reply under it.'));
        }

        if (! $this->inTime($comment['at']->toIso8601String())) {
            $this->refuse(__('Meta allows a message only within 7 days of the comment.'));
        }

        $facebook = $connection->provider === ChannelProvider::Facebook;
        $conversation = $this->ingestor->importThread($connection, [new IncomingMessage(
            provider: $connection->provider,
            accountId: $connection->external_id,
            buyerId: $comment['writerId'],
            mid: 'comment_'.$commentId,
            text: $comment['text'],
            fromShop: false,
            sentAt: $comment['at'],
            context: ['kind' => 'comment', 'mediaId' => $facebook ? null : $postId, 'postId' => $facebook ? $postId : null],
            commentId: $commentId,
            profile: ['name' => $comment['name'], 'username' => $comment['username']],
        )]);

        return $conversation ?? $this->refuse(__('That did not work. Try again.'));
    }

    private function known(ChannelConnection $connection, string $commentId): ?CommentMessage
    {
        return CommentMessage::query()->with('conversation')->where('channel_connection_id', $connection->id)->where('comment_id', $commentId)->first();
    }

    /**
     * They wrote to the shop lately, so messages need no comment to answer.
     */
    private function windowOpen(ChatConversation $conversation): bool
    {
        return $conversation->dmWindowOpen() || $conversation->humanAgentWindowOpen();
    }

    private function inTime(?string $at): bool
    {
        return $at !== null && Carbon::parse($at)->gt(now()->subDays(ChatConversation::COMMENT_REPLY_DAYS));
    }
}
