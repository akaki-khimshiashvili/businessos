<?php

namespace App\Services\Channels;

use App\Enums\HandoffReason;
use App\Events\ChatUpdated;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\User;
use App\Services\Health\Alerter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sends a reply into the buyer's Messenger / Instagram thread (from a person on the chat page, or from the AI assistant)
 * and adds it to the chat.
 *
 * Meta then delivers the same message back as an "echo". It carries the id stored here, so it is not added twice;
 * and if the echo is faster than this, the echo's copy is completed instead. Demo connections skip Meta entirely.
 * A person answering takes the chat over from the assistant.
 *
 * A buyer who only commented under a post (no direct message in the last 24 hours) is answered with Meta's private reply
 * to that comment. Any answered comment also gets a short public reply ("we sent you a message"). Only people do this:
 * the assistant answers direct messages only.
 */
class ChannelReplySender
{
    public function __construct(private MetaClient $meta) {}

    /**
     * Whether a message the shop wrote was sent from here (by a person or the assistant) rather than typed in the Meta apps.
     */
    public static function wasSentFromHere(int $conversationId, string $text): bool
    {
        return Cache::has(self::sentKey($conversationId, $text));
    }

    /**
     * @param  User|null  $sender  The person sending; null for the assistant
     * @param  string|null  $assistantTag  What an assistant message was for (e.g. "which_item"), so it is not asked twice
     *
     * @throws MetaApiException When Meta refuses (expired login, closed 24-hour window, missing permission)
     */
    public function send(ChatConversation $conversation, string $text, ?User $sender, bool $byAssistant = false, ?string $assistantTag = null): void
    {
        $connection = $conversation->channelConnection;

        if ($connection === null || ! $conversation->canReplyInApp()) {
            throw new MetaApiException(__('This chat cannot be answered from here right now.'));
        }

        // Meta may echo the message back before the send call returns: this is how the echo is recognised as ours.
        Cache::put(self::sentKey($conversation->id, $text), true, now()->addMinutes(5));

        // The assistant only talks in direct messages: answering comments (privately or publicly) is left to people.
        $comment = $byAssistant ? null : $conversation->answerableComment();
        $viaComment = ! $conversation->dmWindowOpen() && $comment !== null;
        $recipientId = null;

        try {
            if ($connection->is_demo) {
                $mid = 'demo-'.Str::uuid()->toString();
            } elseif ($viaComment) {
                ['recipientId' => $recipientId, 'mid' => $mid] = $this->meta->privateReply($connection, $comment['id'], $text);
            } else {
                $mid = $this->meta->send($connection, (string) $conversation->external_thread_id, $text);
            }
        } catch (MetaApiException $exception) {
            // An expired or revoked login shows up on the Connected accounts page until the owner reconnects.
            if ($exception->isExpiredLogin()) {
                $connection->update(['status' => ChannelConnection::STATUS_ERROR, 'last_error' => mb_strimwidth($exception->getMessage(), 0, 250, '…')]);
                app(Alerter::class)->raise("channel.{$connection->external_id}", 'warning', "A shop's {$connection->provider->value} connection stopped working",
                    "{$connection->name}: the login expired or was revoked, so messages cannot be answered. The owner has to reconnect it (Settings → Connected accounts).",
                    ['error' => $exception->getMessage()], $connection->shop_id, remindAfterMinutes: 60 * 24);
            }

            throw $exception;
        }

        // Others reading the post see the comment was answered. Best effort: the private answer already went out.
        if ($comment !== null) {
            $this->replyPublicly($connection, $comment['id'], $conversation->language);
        }

        DB::transaction(function () use ($conversation, $connection, $text, $sender, $byAssistant, $assistantTag, $mid, $comment, $recipientId): void {
            $conversation = ChatConversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $messages = $conversation->messages;
            $details = array_filter(['sentBy' => $sender?->name, 'byAssistant' => $byAssistant ?: null, 'assistantTag' => $assistantTag]);
            $echoed = collect($messages)->search(fn (array $message): bool => MetaMessageId::same($message['mid'] ?? null, $mid));

            if ($echoed !== false) {
                $messages[$echoed] = [...$messages[$echoed], ...$details];
            } else {
                $messages[] = [
                    'author' => $connection->name,
                    'fromShop' => true,
                    'text' => $text,
                    'time' => null,
                    'mid' => $mid,
                    'at' => now()->toIso8601String(),
                    ...$details,
                ];
                $conversation->transcript = ltrim($conversation->transcript."\n".$connection->name.': '.$text);
            }

            $conversation->messages = $messages;
            $conversation->last_message_at = now();

            if ($comment !== null) {
                $conversation->pending_comment = null;
            }

            // On Facebook, a commenter and the same person in Messenger have different ids: further messages from them
            // arrive under the Messenger id, so the chat follows it (unless that person already has a chat of their own).
            if ($recipientId !== null && $recipientId !== '' && $recipientId !== $conversation->external_thread_id
                && ! ChatConversation::query()->where('channel_connection_id', $conversation->channel_connection_id)->where('external_thread_id', $recipientId)->exists()) {
                $conversation->external_thread_id = $recipientId;
            }

            // A person answering while the assistant is on (or a comment left for the team): it steps back for this chat.
            if (! $byAssistant && ($conversation->isAnsweredByAi() || $conversation->handoff_reason === HandoffReason::Comment)
                && $conversation->shop?->aiRepliesEnabled() === true) {
                $conversation->handOff(HandoffReason::TakenOver);
            }

            $conversation->save();
        });

        ChatUpdated::dispatch($conversation->shop_id, $conversation->id);
    }

    private function replyPublicly(ChannelConnection $connection, string $commentId, string $language): void
    {
        if ($connection->is_demo) {
            return;
        }

        try {
            $this->meta->replyToComment($connection, $commentId, __('We sent you a private message 💌', [], $language));
        } catch (MetaApiException $exception) {
            Log::info('Public reply under a comment failed', ['connection' => $connection->id, 'error' => $exception->getMessage()]);
        }
    }

    private static function sentKey(int $conversationId, string $text): string
    {
        return 'chat-sent:'.$conversationId.':'.md5(trim($text));
    }
}
