<?php

namespace App\Services\Channels;

use App\Enums\HandoffReason;
use App\Events\ChatUpdated;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sends a reply into the buyer's Messenger / Instagram thread (from a person on the chat page, or from the AI assistant)
 * and adds it to the chat.
 *
 * Meta then delivers the same message back as an "echo". It carries the id stored here, so it is not added twice;
 * and if the echo is faster than this, the echo's copy is completed instead. Demo connections skip Meta entirely.
 * A person answering takes the chat over from the assistant.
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
     *
     * @throws MetaApiException When Meta refuses (expired login, closed 24-hour window, missing permission)
     */
    public function send(ChatConversation $conversation, string $text, ?User $sender, bool $byAssistant = false): void
    {
        $connection = $conversation->channelConnection;

        if ($connection === null || ! $conversation->canReplyInApp()) {
            throw new MetaApiException(__('This chat cannot be answered from here right now.'));
        }

        // Meta may echo the message back before the send call returns: this is how the echo is recognised as ours.
        Cache::put(self::sentKey($conversation->id, $text), true, now()->addMinutes(5));

        try {
            $mid = $connection->is_demo
                ? 'demo-'.Str::uuid()->toString()
                : $this->meta->send($connection, (string) $conversation->external_thread_id, $text);
        } catch (MetaApiException $exception) {
            // An expired or revoked login shows up on the Connected accounts page until the owner reconnects.
            if ($exception->isExpiredLogin()) {
                $connection->update(['status' => ChannelConnection::STATUS_ERROR, 'last_error' => mb_strimwidth($exception->getMessage(), 0, 250, '…')]);
            }

            throw $exception;
        }

        DB::transaction(function () use ($conversation, $connection, $text, $sender, $byAssistant, $mid): void {
            $conversation = ChatConversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $messages = $conversation->messages;
            $details = array_filter(['sentBy' => $sender?->name, 'byAssistant' => $byAssistant ?: null]);
            $echoed = array_search($mid, array_map(fn (array $message): ?string => $message['mid'] ?? null, $messages), true);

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

            // A person answering while the assistant is on: it steps back for this chat.
            if (! $byAssistant && $conversation->isAnsweredByAi() && $conversation->shop?->aiRepliesEnabled() === true) {
                $conversation->handOff(HandoffReason::TakenOver);
            }

            $conversation->save();
        });

        ChatUpdated::dispatch($conversation->shop_id, $conversation->id);
    }

    private static function sentKey(int $conversationId, string $text): string
    {
        return 'chat-sent:'.$conversationId.':'.md5(trim($text));
    }
}
