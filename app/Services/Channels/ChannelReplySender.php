<?php

namespace App\Services\Channels;

use App\Enums\ChatStatus;
use App\Events\ChatUpdated;
use App\Http\Controllers\ChatPhotoController;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\CommentMessage;
use App\Models\Product;
use App\Models\ProductPhoto;
use App\Models\User;
use App\Services\Assistant\PhotosToSend;
use App\Support\Redactor;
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
     * @param  string|null  $publicReply  Only for an automatic answer to a comment (see AnswerComment): what to write under it, "" for nothing
     * @param  list<string>  $buttons  Ready answers the buyer can tap (at most 3, 20 characters each); tapping one sends its words
     *
     * @throws MetaApiException When Meta refuses (expired login, closed 24-hour window, missing permission)
     */
    public function send(ChatConversation $conversation, string $text, ?User $sender, bool $byAssistant = false, ?string $assistantTag = null, array $buttons = [], ?string $publicReply = null): void
    {
        $connection = $conversation->channelConnection;

        if ($connection === null || ! $conversation->canReplyInApp(byPerson: ! $byAssistant)) {
            throw new MetaApiException(__('This chat cannot be answered from here right now.'));
        }

        // Meta may echo the message back before the send call returns: this is how the echo is recognised as ours.
        Cache::put(self::sentKey($conversation->id, $text), true, now()->addMinutes(5));

        // The assistant only talks in direct messages: comments are left to people, unless the owner turned on comment replies.
        $comment = $byAssistant && $publicReply === null ? null : $conversation->answerableComment();
        $viaComment = ! $conversation->dmWindowOpen() && $comment !== null;
        // Past the 24-hour window, a person's message goes out as a human agent reply (allowed for 7 days).
        $humanAgent = ! $byAssistant && ! $viaComment && ! $conversation->dmWindowOpen();
        $recipientId = null;

        try {
            if ($connection->is_demo) {
                $mid = 'demo-'.Str::uuid()->toString();
            } elseif ($viaComment) {
                ['recipientId' => $recipientId, 'mid' => $mid] = $this->meta->privateReply($connection, $comment['id'], $text);
            } else {
                $mid = $this->meta->send($connection, (string) $conversation->external_thread_id, $text, $humanAgent, $buttons);
            }
        } catch (MetaApiException $exception) {
            // An expired or revoked login shows up on the Connected accounts page until the owner reconnects.
            if ($exception->isExpiredLogin()) {
                $connection->markLoginExpired($exception->getMessage());
            }

            throw $exception;
        }

        // Others reading the post see the comment was answered. Best effort: the private answer already went out.
        if ($comment !== null) {
            $this->replyPublicly($connection, $comment['id'], $publicReply ?? __('We sent you a private message 💌', [], $conversation->language));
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

            // A person answering: the assistant stays out of this chat until it is finished.
            if (! $byAssistant) {
                // Theirs from now on, unless a colleague has it (a note about a visit, sent from the calendar, does not take it).
                if ($sender !== null && $conversation->status === ChatStatus::Open && ! $conversation->isClaimedByOther($sender->id)) {
                    $conversation->claimFor($sender);
                }

                $conversation->personWrote($conversation->shop?->aiRepliesEnabled() === true);
            }

            $conversation->save();
            CommentMessage::answered($conversation, $byAssistant);
        });

        ChatUpdated::dispatch($conversation->shop_id, $conversation->id);
    }

    /**
     * Sends a product's photo (its main one, or $photo) into the buyer's thread (the assistant only) and adds it to the chat as a message with no
     * words. Meta echoes a picture back with no text, so that echo is recognised as ours too.
     *
     * @throws MetaApiException When Meta refuses (expired login, closed 24-hour window, missing permission)
     */
    public function sendPhoto(ChatConversation $conversation, Product $product, ?ProductPhoto $photo = null): void
    {
        $connection = $conversation->channelConnection;

        if ($connection === null || ! $conversation->canReplyInApp(byPerson: false)) {
            throw new MetaApiException(__('This chat cannot be answered from here right now.'));
        }

        Cache::put(self::sentKey($conversation->id, '[photo:'.$product->id.']'), true, now()->addMinutes(5));
        Cache::put(self::sentKey($conversation->id, ''), true, now()->addMinutes(5));

        try {
            $mid = $connection->is_demo
                ? 'demo-'.Str::uuid()->toString()
                : $this->meta->sendImage($connection, (string) $conversation->external_thread_id, ChatPhotoController::url($product, $photo));
        } catch (MetaApiException $exception) {
            if ($exception->isExpiredLogin()) {
                $connection->markLoginExpired($exception->getMessage());
            }

            throw $exception;
        }

        DB::transaction(function () use ($conversation, $connection, $product, $photo, $mid): void {
            $conversation = ChatConversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $messages = $conversation->messages;
            $details = ['byAssistant' => true, 'productIds' => [$product->id], 'sentPhotos' => PhotosToSend::remembered([['product' => $product, 'photo' => $photo]])];
            $echoed = collect($messages)->search(fn (array $message): bool => MetaMessageId::same($message['mid'] ?? null, $mid));

            if ($echoed !== false) {
                $messages[$echoed] = [...$messages[$echoed], ...$details];
            } else {
                $messages[] = [
                    'author' => $connection->name,
                    'fromShop' => true,
                    'text' => '',
                    'time' => null,
                    'mid' => $mid,
                    'at' => now()->toIso8601String(),
                    'attachment' => 'image',
                    ...$details,
                ];
                $conversation->transcript = ltrim($conversation->transcript."\n".$connection->name.': [image]');
            }

            $conversation->messages = $messages;
            $conversation->last_message_at = now();
            $conversation->save();
        });

        ChatUpdated::dispatch($conversation->shop_id, $conversation->id);
    }

    private function replyPublicly(ChannelConnection $connection, string $commentId, string $text): void
    {
        if ($connection->is_demo || $text === '') {
            return;
        }

        try {
            $this->meta->replyToComment($connection, $commentId, $text);
        } catch (MetaApiException $exception) {
            Log::info('Public reply under a comment failed', ['connection' => $connection->id, 'error' => Redactor::scrub($exception->getMessage())]);
        }
    }

    private static function sentKey(int $conversationId, string $text): string
    {
        return 'chat-sent:'.$conversationId.':'.md5(trim($text));
    }
}
