<?php

namespace App\Services\Channels;

use App\Enums\ChannelProvider;
use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\HandoffReason;
use App\Events\ChatUpdated;
use App\Jobs\AnswerChatAutomatically;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Notifications\NewChatNotification;
use App\Services\Chat\ChatAnalyzer;
use App\Services\Chat\LeadCapture;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Puts one imported message into the buyer's chat: one chat per buyer per connected account, kept going over time.
 *
 * - The first message from a buyer creates the chat; a buyer writing after it was handled reopens it as a new request.
 *   Only the current request is analysed, so a question today is not sorted by an order from last week.
 * - The shop's own messages (written in the Meta apps, or sent from here) are kept too, so the thread is complete.
 * - Meta may deliver a message twice: a message already in the chat (same id) is skipped.
 * - The team is notified when a request starts; every change refreshes open screens live.
 * - With the AI assistant on: it answers the buyer (a few seconds later, so a burst gets one reply) and the team is only
 *   notified when it hands the chat over. Someone answering in the Instagram / Messenger app takes the chat over.
 */
class ChannelMessageIngestor
{
    public function __construct(
        private ChatAnalyzer $analyzer,
        private LeadCapture $leads,
        private CurrentShop $currentShop,
        private MetaClient $meta,
    ) {}

    /**
     * @param  array{name: string|null, username: string|null}|null  $profile  Known buyer details (the simulator); otherwise asked from Meta for a new chat
     * @return ChatConversation|null The chat, or null when the account is not connected to any shop
     */
    public function ingest(IncomingMessage $incoming, ?array $profile = null): ?ChatConversation
    {
        $connection = ChannelConnection::withoutGlobalScope(ShopScope::class)
            ->where('provider', $incoming->provider)
            ->where('external_id', $incoming->accountId)
            ->first();

        if ($connection === null) {
            return null;
        }

        $shop = Shop::query()->findOrFail($connection->shop_id);

        return $this->currentShop->runAs($shop, function () use ($shop, $connection, $incoming, $profile): ChatConversation {
            try {
                return $this->ingestInShop($shop, $connection, $incoming, $profile);
            } catch (UniqueConstraintViolationException) {
                // Two first messages of a new chat arrived together and the other one created it: add to that chat.
                return $this->ingestInShop($shop, $connection, $incoming, $profile);
            }
        });
    }

    /**
     * @param  array{name: string|null, username: string|null}|null  $profile
     */
    private function ingestInShop(Shop $shop, ChannelConnection $connection, IncomingMessage $incoming, ?array $profile): ChatConversation
    {
        $exists = ChatConversation::query()
            ->where('channel_connection_id', $connection->id)
            ->where('external_thread_id', $incoming->buyerId)
            ->exists();

        // Asked once per buyer, and outside the transaction: it is a network call.
        $profile ??= $exists || $connection->is_demo ? null : $this->meta->profile($connection, $incoming->buyerId);

        $aiEnabled = $shop->aiRepliesEnabled();

        [$conversation, $changed, $startedRequest] = DB::transaction(function () use ($connection, $incoming, $profile, $aiEnabled): array {
            $conversation = ChatConversation::query()
                ->where('channel_connection_id', $connection->id)
                ->where('external_thread_id', $incoming->buyerId)
                ->lockForUpdate()
                ->first()
                ?? $this->newConversation($connection, $incoming, $profile);

            if (collect($conversation->messages)->contains(fn (array $message): bool => ($message['mid'] ?? null) === $incoming->mid)) {
                return [$conversation, false, false];
            }

            $startsRequest = ! $incoming->fromShop && (! $conversation->exists || $conversation->status === ChatStatus::Done);
            $this->append($conversation, $connection, $incoming, $startsRequest);

            // Typed by someone in the Meta apps (not sent from here): a person is answering, so the assistant steps back.
            if ($incoming->fromShop && $aiEnabled && $conversation->exists && $conversation->isAnsweredByAi()
                && ! ChannelReplySender::wasSentFromHere($conversation->id, $incoming->text)) {
                $conversation->handOff(HandoffReason::TakenOver);
            }

            if (! $incoming->fromShop) {
                $this->analyse($conversation, $startsRequest);
            }

            $conversation->save();

            return [$conversation, true, $startsRequest];
        });

        if ($changed) {
            ChatUpdated::dispatch($shop->id, $conversation->id);
        }

        $assistantAnswers = $aiEnabled && $conversation->status === ChatStatus::Open && $conversation->isAnsweredByAi();

        if ($changed && ! $incoming->fromShop && $assistantAnswers) {
            AnswerChatAutomatically::dispatch($conversation->id)->delay(now()->addSeconds((int) config('businessos.assistant.reply_delay')));
        }

        // With the assistant answering, the team hears about the chat when it is handed to them.
        if ($startedRequest && ! $assistantAnswers) {
            Notification::send($shop->recipients(), new NewChatNotification($conversation, $this->preview($incoming)));
        }

        return $conversation;
    }

    /**
     * @param  array{name: string|null, username: string|null}|null  $profile
     */
    private function newConversation(ChannelConnection $connection, IncomingMessage $incoming, ?array $profile): ChatConversation
    {
        // Instagram chats are labelled with the handle (it finds the customer and opens the thread); Messenger with the name.
        $buyerName = $connection->provider === ChannelProvider::Instagram
            ? ($profile['username'] ?? $profile['name'] ?? null)
            : ($profile['name'] ?? null);

        return new ChatConversation([
            'channel_connection_id' => $connection->id,
            'external_thread_id' => $incoming->buyerId,
            'channel' => $connection->provider->channel(),
            // A thread whose first message we see is the shop's own (it started before the account was connected): history, nothing to do.
            'status' => ChatStatus::Done,
            'intent' => ChatIntent::Info,
            'tags' => [],
            'confidence' => 0,
            'analyzer' => $this->analyzer->name(),
            'buyer_name' => $buyerName !== null ? mb_substr($buyerName, 0, 120) : null,
            'language' => 'ka',
            'transcript' => '',
            'messages' => [],
            'request_from' => 0,
            'extracted' => ['phone' => null, 'city' => null, 'address' => null, 'items' => []],
        ]);
    }

    private function append(ChatConversation $conversation, ChannelConnection $connection, IncomingMessage $incoming, bool $startsRequest): void
    {
        $messages = $conversation->messages;
        $author = $incoming->fromShop ? $connection->name : $conversation->buyer_name;

        if ($startsRequest) {
            $conversation->request_from = count($messages);
            $conversation->request_started_at = $incoming->sentAt;
            $conversation->status = ChatStatus::Open;
        }

        $messages[] = array_filter([
            'author' => $author,
            'fromShop' => $incoming->fromShop,
            'text' => $incoming->text,
            'time' => null,
            'mid' => $incoming->mid,
            'at' => $incoming->sentAt->toIso8601String(),
            'attachment' => $incoming->attachment,
        ], fn (mixed $value, string $key): bool => $value !== null || in_array($key, ['author', 'time'], true), ARRAY_FILTER_USE_BOTH);

        $conversation->messages = $messages;
        $conversation->transcript = ltrim($conversation->transcript."\n".($author ?? '').': '.($incoming->text !== '' ? $incoming->text : '['.$incoming->attachment.']'));
        $conversation->last_message_at = $incoming->sentAt;

        if (! $incoming->fromShop) {
            $conversation->last_buyer_message_at = $incoming->sentAt;
        }
    }

    /**
     * Re-reads the current request. A topic a person set by hand stays, until the buyer starts a new request.
     */
    private function analyse(ChatConversation $conversation, bool $startsRequest): void
    {
        $messages = array_values(array_filter($conversation->currentMessages(), fn (array $message): bool => $message['text'] !== ''));

        if ($messages === []) {
            return;
        }

        $analysis = $this->analyzer->analyzeMessages($messages);
        $sortedByHand = ! $startsRequest && $conversation->confidence === 100;

        if (! $sortedByHand) {
            $conversation->intent = $analysis->intent;
            $conversation->tags = array_map(fn (ChatIntent $tag): string => $tag->value, $analysis->tags);
            $conversation->confidence = $analysis->confidence;
        }

        $conversation->language = $analysis->language;
        $conversation->analyzer = $this->analyzer->name();
        $conversation->extracted = $analysis->extracted();

        // Everyone who writes is kept as a customer or potential customer; new details fill blanks only.
        $customer = $this->leads->capture($conversation->channel, $conversation->buyer_name, $analysis->phone, $analysis->city, $analysis->address);
        $conversation->customer_id ??= $customer?->id;
    }

    private function preview(IncomingMessage $incoming): string
    {
        $text = $incoming->text !== '' ? $incoming->text : '📎';

        return mb_strimwidth(preg_replace('/\s+/u', ' ', $text) ?? '', 0, 100, '…');
    }
}
