<?php

namespace App\Services\Channels;

use App\Enums\ChannelProvider;
use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\HandoffReason;
use App\Events\ChatUpdated;
use App\Jobs\AnswerChatAutomatically;
use App\Jobs\AnswerComment;
use App\Jobs\SendBankTransferDetails;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\CommentMessage;
use App\Models\Product;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Notifications\BuyerKeepsWritingNotification;
use App\Notifications\NewChatNotification;
use App\Services\Assistant\ChatConsentGate;
use App\Services\Assistant\ConsentRecords;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Chat\BankTransferDetails;
use App\Services\Chat\ChatAnalyzer;
use App\Services\Chat\LeadCapture;
use App\Services\Chat\LeadScoring;
use App\Services\Chat\WebsiteOrderMessage;
use App\Services\Comments\CommentReplies;
use App\Services\Leads\ShopLeads;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Puts one imported message into the buyer's chat: one chat per buyer per connected account, kept going over time.
 *
 * - The first message from a buyer creates the chat; a buyer writing after it was handled reopens it as a new request.
 *   Only the current request is analysed, so a question today is not sorted by an order from last week.
 * - The shop's own messages (written in the Meta apps, or sent from here) are kept too, so the thread is complete.
 * - Meta may deliver a message twice: a message already in the chat (same id) is skipped.
 * - After config businessos.assistant.session_idle_hours with no messages, a buyer writing again starts a new request, and
 *   the assistant does not carry the old messages or order into it. A conversation that keeps going is never cut.
 * - A chat the team deleted is not rebuilt from the messages Meta re-delivers: only messages written after it was deleted count.
 * - The team is notified when a request starts; every change refreshes open screens live.
 * - With the AI assistant on: it answers the buyer's direct messages (a few seconds later, so a burst gets one reply) and the
 *   team is only notified when it hands the chat over. Comments under posts are never answered automatically: they go to
 *   the team. Someone answering in the Instagram / Messenger app takes the chat over.
 */
class ChannelMessageIngestor
{
    public function __construct(
        private ChatAnalyzer $analyzer,
        private WebsiteOrderMessage $websiteOrder,
        private BankTransferDetails $bankTransfer,
        private LeadCapture $leads,
        private LeadScoring $leadScoring,
        private ShopLeads $shopLeads,
        private CurrentShop $currentShop,
        private MetaClient $meta,
        private MessageEnricher $enricher,
        private ChatConsentGate $consent,
        private ConsentRecords $consentRecords,
        private CommentReplies $commentReplies,
    ) {}

    /**
     * Remembers the moment a chat was deleted, so what Meta delivers again afterwards (the last minutes of the thread, a
     * webhook sent twice) is not put back into a new chat. Without it the assistant's own earlier replies would come back
     * as messages "typed by a person" and the assistant would stop answering.
     */
    public static function rememberCleared(ChatConversation $conversation): void
    {
        if ($conversation->channel_connection_id === null || $conversation->external_thread_id === null) {
            return;
        }

        Cache::put(self::clearedKey($conversation->channel_connection_id, $conversation->external_thread_id), now()->format('Y-m-d\\TH:i:s.uP'), now()->addDays(2));
    }

    private static function clearedKey(int $connectionId, string $buyerId): string
    {
        return 'chat-cleared:'.$connectionId.':'.$buyerId;
    }

    /**
     * Whether the message was written before its chat was deleted (so it belongs to the deleted chat).
     */
    private function writtenBeforeCleared(ChannelConnection $connection, IncomingMessage $incoming): bool
    {
        $clearedAt = Cache::get(self::clearedKey($connection->id, $incoming->buyerId));

        return is_string($clearedAt) && $incoming->sentAt->lte(Carbon::parse($clearedAt));
    }

    /**
     * @param  array{name: string|null, username: string|null}|null  $profile  Known buyer details (the simulator); otherwise asked from Meta for a new chat
     * @return ChatConversation|null The chat, or null when the account is not connected to any shop, the message belongs to a chat that was deleted, or nobody wrote it (Meta's own line)
     */
    public function ingest(IncomingMessage $incoming, ?array $profile = null): ?ChatConversation
    {
        // Meta's own line, not someone from the team taking the chat over from the assistant.
        if ($incoming->isMetaCommentNotice()) {
            return null;
        }

        $connection = ChannelConnection::withoutGlobalScope(ShopScope::class)
            ->where('provider', $incoming->provider)
            ->where('external_id', $incoming->accountId)
            ->first();

        if ($connection === null) {
            return null;
        }

        $shop = Shop::query()->findOrFail($connection->shop_id);

        return $this->currentShop->runAs($shop, function () use ($shop, $connection, $incoming, $profile): ?ChatConversation {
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
    private function ingestInShop(Shop $shop, ChannelConnection $connection, IncomingMessage $incoming, ?array $profile): ?ChatConversation
    {
        if ($this->writtenBeforeCleared($connection, $incoming)) {
            return null;
        }

        $exists = ChatConversation::query()
            ->where('channel_connection_id', $connection->id)
            ->where('external_thread_id', $incoming->buyerId)
            ->exists();

        // Meta delivers some messages twice: skip before downloading anything.
        if ($exists && $this->alreadyHas($connection, $incoming)) {
            return ChatConversation::query()->where('channel_connection_id', $connection->id)->where('external_thread_id', $incoming->buyerId)->firstOrFail();
        }

        // Asked once per buyer, and outside the transaction: it is a network call. Comments say who wrote them.
        $profile ??= $incoming->profile ?? ($exists || $connection->is_demo ? null : $this->meta->profile($connection, $incoming->buyerId));

        // Photos, the post or story it answers, and which product it is about (network calls too).
        $extras = $incoming->fromShop ? null : $this->enricher->enrich($connection, $incoming, readPosts: $this->mayRead($shop, $connection, $incoming->buyerId));

        $aiEnabled = $shop->aiRepliesEnabled();

        [$conversation, $changed, $startedRequest] = DB::transaction(function () use ($connection, $incoming, $profile, $aiEnabled, $extras): array {
            $conversation = ChatConversation::query()
                ->where('channel_connection_id', $connection->id)
                ->where('external_thread_id', $incoming->buyerId)
                ->lockForUpdate()
                ->first()
                ?? $this->newConversation($connection, $incoming, $profile);

            if (collect($conversation->messages)->contains(fn (array $message): bool => MetaMessageId::same($message['mid'] ?? null, $incoming->mid))) {
                return [$conversation, false, false];
            }

            $sessionExpired = ! $incoming->fromShop && $conversation->exists && $this->sessionExpired($conversation, $incoming);
            $startsRequest = ! $incoming->fromShop && (! $conversation->exists || $conversation->status === ChatStatus::Done || $sessionExpired);
            $this->append($conversation, $connection, $incoming, $startsRequest, $extras);

            // A new session after an order was handed to the team: the buyer's new message is the assistant's again.
            if ($sessionExpired && $aiEnabled && $conversation->handoff_reason === HandoffReason::OrderReady) {
                $conversation->handBackToAi();
            }

            // Typed by someone in the Meta apps (not sent from here): a person is talking to this buyer, so the assistant
            // stays out of it. Also when the owner writes first (a chat we have not seen yet) or into a handled chat.
            // Not for one written before the chat was handed back and only delivered now.
            $beforeHandBack = $conversation->ai_resumed_at !== null && $incoming->sentAt->lte($conversation->ai_resumed_at);

            if ($incoming->fromShop && ! $beforeHandBack && (! $conversation->exists || ! ChannelReplySender::wasSentFromHere($conversation->id, $incoming->text))) {
                $conversation->personWrote($aiEnabled);
            }

            // A chat left with the team that nobody from the team is answering: the assistant answers the buyer.
            if ($aiEnabled && ! $incoming->fromShop && ! $incoming->isComment() && $conversation->status === ChatStatus::Open && $conversation->goesBackToAi()) {
                $conversation->handBackToAi();
            }

            if ($aiEnabled && ! $incoming->fromShop) {
                $this->routeForAssistant($conversation, $incoming);
            }

            // The buyer answers someone from the team who wrote a moment ago (even if they already pressed "Finished"):
            // that is still their conversation, not the assistant's.
            if ($aiEnabled && ! $incoming->fromShop && ! $incoming->isComment() && $conversation->isAnsweredByAi() && $conversation->personWroteRecently()) {
                $conversation->handOff(HandoffReason::TakenOver);
            }

            if (! $incoming->fromShop) {
                $this->analyse($conversation, $startsRequest);
                // Someone on the shop's blacklist: the AI does not answer this chat either.
                $conversation->followCustomerBlacklist();
            }

            $this->saveWithConsent($conversation);
            $this->markComments($conversation, $incoming);

            return [$conversation, true, $startsRequest];
        });

        if ($changed) {
            ChatUpdated::dispatch($shop->id, $conversation->id);
        }

        // A clinic's patient saying yes or no to the AI, or taking the yes back, whoever is answering the chat.
        if ($changed && ! $incoming->fromShop && ! $incoming->isComment()) {
            $agreedBefore = $this->consent->allows($shop, $conversation);
            $this->consent->readAnswer($conversation, $shop);

            // Just agreed: what they wrote while waiting for the question is sorted now.
            if (! $agreedBefore && $this->consent->allows($shop, $conversation)) {
                $this->analyse($conversation, false);
                $conversation->save();
            }
        }

        $assistantAnswers = $aiEnabled && $conversation->status === ChatStatus::Open && $conversation->assistantMayAnswer();

        // Only direct messages are answered automatically; comments under posts are for the team.
        if ($changed && ! $incoming->fromShop && ! $incoming->isComment() && ($assistantAnswers || ($aiEnabled && $conversation->status === ChatStatus::Open && $conversation->isWaitingForPerson()))) {
            AnswerChatAutomatically::dispatch($conversation->id)->delay(now()->addSeconds(max($this->replyWait($incoming), $this->consent->pause($conversation, $shop))));
        }

        if ($changed && ! $incoming->fromShop && $this->consent->allows($shop, $conversation)) {
            $this->leadScoring->fromBuyerMessage($conversation, $incoming->text, $assistantAnswers && ! $incoming->isComment(), $incoming->sentAt, $incoming->isComment());
        }

        // With nobody answering automatically, the bank details are still sent on their own.
        if ($changed && ! $incoming->fromShop && ! $incoming->isComment() && ! $assistantAnswers && $this->bankTransfer->asksFor($incoming->text, $shop)) {
            SendBankTransferDetails::dispatch($conversation->id);
        }

        // A buyer blocked from AI replies waits quietly: the team answers whenever they like, without alerts.
        if ($changed && ! $incoming->fromShop && ! $incoming->isComment() && ! $conversation->isBlockedFromAi()) {
            $this->alertIfBuyerKeepsWriting($shop, $conversation);
        }

        // The owner's ready answers to comments; the team hears about it only when nothing could be sent.
        if ($changed && $incoming->isComment() && $this->commentReplies->answerTo($conversation, $shop) !== null) {
            AnswerComment::dispatch($conversation->id, tellTeam: true)->delay(now()->addSeconds((int) config('businessos.comments.reply_delay')));

            return $conversation;
        }

        if ($changed && ! $incoming->fromShop && ! $conversation->isBlockedFromAi()) {
            if ($incoming->isComment()) {
                // Nobody answers a comment automatically from here on, so the team hears about every one, also from someone
                // whose chat is already open. The bell shows the comments under one post together.
                $comment = collect($conversation->messages)->last(fn (array $message): bool => ($message['mid'] ?? null) === $incoming->mid);
                Notification::send($shop->recipients(), new NewChatNotification($conversation, $this->preview($incoming), $comment ?? []));
            } elseif ($startedRequest && ! $assistantAnswers) {
                // With the assistant answering, the team hears about the chat when it is handed to them.
                Notification::send($shop->recipients(), new NewChatNotification($conversation, $this->preview($incoming)));
            }
        }

        return $conversation;
    }

    /**
     * Keeps which commenters were written to: a comment waits for a message, and a message from the shop (also one typed in
     * the Instagram or Messenger app) answers the ones before it.
     */
    private function markComments(ChatConversation $conversation, IncomingMessage $incoming): void
    {
        if ($incoming->commentId !== null) {
            CommentMessage::received($conversation, $incoming->commentId);
        } elseif ($incoming->fromShop) {
            CommentMessage::answered($conversation, byAssistant: false);
        }
    }

    /**
     * Whether the chat was quiet for longer than config businessos.assistant.session_idle_hours before this message (read
     * before the message is added, so last_message_at is still the previous message).
     */
    private function sessionExpired(ChatConversation $conversation, IncomingMessage $incoming): bool
    {
        $hours = (int) config('businessos.assistant.session_idle_hours');
        $lastActivity = $conversation->last_message_at ?? $conversation->request_started_at;

        return $hours >= 1
            && $lastActivity !== null
            && $incoming->sentAt->gt($lastActivity->copy()->addHours($hours));
    }

    /**
     * A whole thread brought in on purpose ("Import a chat"): the messages missing from the buyer's chat are added in
     * order, then the thread is read once (topic, items, phone, address, customer). Nothing goes out: the AI assistant
     * never answers old messages and nobody is alerted, since the person importing it is looking at it. A chat that was
     * not open yet opens with the team (in the pile for its topic); one already open keeps whoever is answering it.
     *
     * @param  list<IncomingMessage>  $messages  All from one thread with one buyer
     */
    public function importThread(ChannelConnection $connection, array $messages): ?ChatConversation
    {
        $messages = collect($messages)->reject(fn (IncomingMessage $message): bool => $message->isMetaCommentNotice())->sortBy(fn (IncomingMessage $message): int => $message->sentAt->getTimestampMs())->values();
        $buyerMessage = $messages->first(fn (IncomingMessage $message): bool => ! $message->fromShop);

        // Only the shop wrote: there is nothing to read or answer.
        if ($buyerMessage === null) {
            return null;
        }

        $shop = Shop::query()->findOrFail($connection->shop_id);

        return $this->currentShop->runAs($shop, function () use ($shop, $connection, $messages, $buyerMessage): ChatConversation {
            $profile = $buyerMessage->profile ?? ($connection->is_demo ? null : $this->meta->profile($connection, $buyerMessage->buyerId));

            // Photos and shared posts point at products (network calls, so outside the transaction).
            $extras = $messages->map(fn (IncomingMessage $message): ?array => ! $message->fromShop && ($message->media !== [] || $message->context !== null)
                ? $this->enricher->enrich($connection, $message, readPosts: $this->mayRead($shop, $connection, $message->buyerId))
                : null);

            $conversation = DB::transaction(function () use ($connection, $messages, $buyerMessage, $profile, $extras): ChatConversation {
                $conversation = ChatConversation::query()
                    ->where('channel_connection_id', $connection->id)
                    ->where('external_thread_id', $buyerMessage->buyerId)
                    ->lockForUpdate()
                    ->first()
                    ?? $this->newConversation($connection, $buyerMessage, $profile);

                $wasOpen = $conversation->exists && $conversation->status === ChatStatus::Open;
                $known = collect($conversation->messages)->pluck('mid')->filter(fn (mixed $mid): bool => is_string($mid))->map(fn (string $mid): string => MetaMessageId::key($mid))->all();

                foreach ($messages as $index => $message) {
                    if (! in_array(MetaMessageId::key($message->mid), $known, true)) {
                        $this->append($conversation, $connection, $message, false, $extras[$index]);
                    }
                }

                // Keep the thread in time order (an import can bring messages older than the ones already here).
                $ordered = collect($conversation->messages)->sortBy(fn (array $message): string => (string) ($message['at'] ?? ''))->values()->all();
                $conversation->messages = $ordered;
                $conversation->transcript = collect($ordered)
                    ->map(fn (array $message): string => ($message['author'] ?? '').': '.($message['text'] !== '' ? $message['text'] : '['.($message['attachment'] ?? '…').']'))
                    ->implode("\n");
                $lastAt = collect($ordered)->pluck('at')->filter()->last();
                $lastBuyerAt = collect($ordered)->where('fromShop', false)->pluck('at')->filter()->last();
                $conversation->last_message_at = $lastAt !== null ? Carbon::parse($lastAt) : $conversation->last_message_at;
                $conversation->last_buyer_message_at = $lastBuyerAt !== null ? Carbon::parse($lastBuyerAt) : $conversation->last_buyer_message_at;

                if (! $wasOpen) {
                    // The whole imported thread is the request to look at, and it is the team's.
                    $conversation->status = ChatStatus::Open;
                    $conversation->request_from = 0;
                    $conversation->request_started_at = $messages->first()->sentAt;
                    $conversation->handler = ChatConversation::HANDLER_PERSON;
                    $conversation->handoff_reason = null;
                    $conversation->handoff_at = null;
                }

                $this->analyse($conversation, ! $wasOpen);
                $conversation->followCustomerBlacklist();
                $this->saveWithConsent($conversation);
                $messages->reject(fn (IncomingMessage $message): bool => in_array(MetaMessageId::key($message->mid), $known, true))
                    ->each(fn (IncomingMessage $message) => $this->markComments($conversation, $message));

                return $conversation;
            });

            if ($shop->isShop()) {
                $this->shopLeads->readChat($conversation);
            }

            ChatUpdated::dispatch($shop->id, $conversation->id);

            return $conversation;
        });
    }

    /**
     * A buyer waiting for a person (handed over, or taken over by the team) who keeps writing without an answer: the
     * team is told at every few unanswered messages, so a busy chat is not missed and one buyer cannot flood the bell.
     */
    private function alertIfBuyerKeepsWriting(Shop $shop, ChatConversation $conversation): void
    {
        $every = (int) config('businessos.assistant.busy_buyer_every');

        if ($every < 1 || $conversation->status !== ChatStatus::Open || $conversation->handler !== ChatConversation::HANDLER_PERSON) {
            return;
        }

        $waiting = 0;

        foreach (array_reverse($conversation->currentMessages()) as $message) {
            if ($message['fromShop']) {
                break;
            }

            if (($message['comment'] ?? false) !== true) {
                $waiting++;
            }
        }

        if ($waiting > 0 && $waiting % $every === 0) {
            $team = $shop->recipients();
            // Someone is already on it: only they are told.
            $claimer = $conversation->isClaimed() ? $team->where('id', $conversation->claimed_by) : $team->take(0);

            Notification::send($claimer->isNotEmpty() ? $claimer : $team, new BuyerKeepsWritingNotification($conversation, $waiting));
        }
    }

    /**
     * The assistant answers direct messages only. A comment under a post goes to the team, unless the buyer is already
     * talking in DMs (then the assistant keeps the DM conversation). A buyer who commented and then writes a DM is the
     * assistant's again.
     */
    private function routeForAssistant(ChatConversation $conversation, IncomingMessage $incoming): void
    {
        if (! $incoming->isComment()) {
            if ($conversation->handoff_reason === HandoffReason::Comment) {
                $conversation->handBackToAi();
            }

            return;
        }

        if ($conversation->isAnsweredByAi() && ! $conversation->dmWindowOpen()) {
            $conversation->handOff(HandoffReason::Comment);
        }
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

        $conversation = new ChatConversation([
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

        // A clinic's patient whose earlier chat was deleted: what they answered about the AI is still known.
        if ($this->consent->appliesTo($this->currentShop->get())) {
            $this->consentRecords->restore($conversation);
        }

        return $conversation;
    }

    private function saveWithConsent(ChatConversation $conversation): void
    {
        $isNew = ! $conversation->exists;
        $conversation->save();

        if ($isNew && $this->consent->appliesTo($this->currentShop->get())) {
            $this->consentRecords->adopt($conversation);
        }
    }

    /**
     * Whether this message is already in the buyer's chat (checked without loading it).
     */
    private function alreadyHas(ChannelConnection $connection, IncomingMessage $incoming): bool
    {
        return ChatConversation::query()
            ->where('channel_connection_id', $connection->id)
            ->where('external_thread_id', $incoming->buyerId)
            ->whereRaw('messages::text like ?', ['%"mid":'.json_encode($incoming->mid).'%'])
            ->exists();
    }

    /**
     * @param  array{media: list<array<string, mixed>>, context: array<string, mixed>|null, productIds: list<int>, matchedBy: string|null, seen?: string|null, seenItems?: list<array{description: string, productId: int|null}>}|null  $extras
     */
    private function append(ChatConversation $conversation, ChannelConnection $connection, IncomingMessage $incoming, bool $startsRequest, ?array $extras = null): void
    {
        $messages = $conversation->messages;
        $author = $incoming->fromShop ? $connection->name : $conversation->buyer_name;

        if ($startsRequest) {
            $conversation->request_from = count($messages);
            $conversation->request_started_at = $incoming->sentAt;
            $conversation->status = ChatStatus::Open;
            // A new chat session: the assistant's replies are counted afresh ("Might need help", the note sent when the AI replies run out).
            $conversation->ai_replies = 0;
            $conversation->review_cleared = false;
            // What the assistant was told about the previous request when it took over from a person no longer applies.
            $conversation->ai_session_summary = null;
        }

        $messages[] = array_filter([
            'author' => $author,
            'fromShop' => $incoming->fromShop,
            'text' => $incoming->text,
            'time' => null,
            'mid' => $incoming->mid,
            'replyTo' => $incoming->replyToMid,
            'at' => $incoming->sentAt->toIso8601String(),
            'attachment' => $incoming->attachment,
            'media' => ($extras['media'] ?? []) ?: null,
            'context' => $extras['context'] ?? null,
            'comment' => $incoming->isComment() ?: null,
            'productIds' => ($extras['productIds'] ?? []) ?: null,
            'matchedBy' => $extras['matchedBy'] ?? null,
            'seen' => $extras['seen'] ?? null,
            'seenItems' => ($extras['seenItems'] ?? []) ?: null,
        ], fn (mixed $value, string $key): bool => $value !== null || in_array($key, ['author', 'time'], true), ARRAY_FILTER_USE_BOTH);

        $conversation->messages = $messages;
        $conversation->transcript = ltrim($conversation->transcript."\n".($author ?? '').': '.($incoming->text !== '' ? $incoming->text : '['.$incoming->attachment.']'));
        $conversation->last_message_at = $incoming->sentAt;

        // A direct message opens Meta's 24-hour window; a comment can be answered privately for 7 days instead.
        if ($incoming->isComment()) {
            $conversation->pending_comment = ['id' => (string) $incoming->commentId, 'at' => $incoming->sentAt->toIso8601String()];
        } elseif (! $incoming->fromShop) {
            $conversation->last_buyer_message_at = $incoming->sentAt;
        }

        // The buyer tapped an ad to write: the chat (and any order from it) counts for that ad.
        $adId = $incoming->context['adId'] ?? null;

        if (! $incoming->fromShop && ($incoming->context['kind'] ?? null) === 'ad' && is_string($adId) && $adId !== '') {
            $conversation->ad_external_id = $adId;
            $conversation->ad_started_at = $incoming->sentAt;
        }
    }

    /**
     * Whether anything automatic may look at what this person writes: always, except a clinic's patient who has not agreed.
     */
    private function mayRead(Shop $shop, ChannelConnection $connection, string $buyerId): bool
    {
        if (! $this->consent->appliesTo($shop)) {
            return true;
        }

        $conversation = ChatConversation::query()->where('channel_connection_id', $connection->id)->where('external_thread_id', $buyerId)->first();

        return $conversation !== null && $this->consent->allows($shop, $conversation);
    }

    /**
     * A clinic's patient who has not agreed: who they are is kept (their account, and on WhatsApp their number) and the
     * language, for the clinic's own fixed messages. Nothing they wrote is sorted, scored or picked out.
     */
    private function keepUnread(ChatConversation $conversation, ?string $whatsappPhone): void
    {
        $words = array_values(array_filter($conversation->currentMessages(), fn (array $message): bool => $message['text'] !== ''));
        $conversation->language = $words === [] ? $conversation->language : $this->analyzer->analyzeMessages($words)->language;
        $conversation->forgetAnalysis();
        $conversation->customer_id = $this->leads->captureFromChat($conversation, $whatsappPhone, null, null)->id ?? $conversation->customer_id;
    }

    /**
     * Re-reads the current request. A topic a person set by hand stays, until the buyer starts a new request.
     */
    private function analyse(ChatConversation $conversation, bool $startsRequest): void
    {
        // On WhatsApp the buyer's number is who they are: the order has a phone even when they never type it.
        $whatsappPhone = $conversation->isWhatsapp() && $conversation->external_thread_id !== null
            ? PhoneNormalizer::normalizeMobile($conversation->external_thread_id) ?? '+'.ltrim($conversation->external_thread_id, '+')
            : null;

        if (! $this->consent->allows($this->currentShop->get(), $conversation)) {
            $this->keepUnread($conversation, $whatsappPhone);

            return;
        }

        $messages = array_values(array_filter($conversation->currentMessages(), fn (array $message): bool => $message['text'] !== ''));
        $hinted = $this->hintedProducts($conversation);

        if ($messages === []) {
            // Only a photo or a story reaction so far: someone pointing at an item usually wants to know if it is there.
            $conversation->intent = $this->currentShop->get()?->isShop() === false ? ChatIntent::Info : ChatIntent::Stock;
            $conversation->tags = $hinted === [] ? [] : [ChatIntent::Price->value];
            $conversation->confidence = $hinted === [] ? 0 : 60;
            // A new request starts from nothing: nothing of the previous order (or of what the assistant understood) is kept.
            $base = $startsRequest ? ['phone' => null, 'city' => null, 'address' => null, 'items' => []] : $conversation->extracted;
            $conversation->extracted = [...$base, 'items' => $hinted];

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
        $extracted = $analysis->extracted();

        $extracted['phone'] ??= $whatsappPhone;

        // "Price?" under a post, or a photo: the words name no product, the post or the picture does.
        if ($extracted['items'] === [] && $hinted !== []) {
            $extracted['items'] = $hinted;
        }

        // Within the same request, what the AI assistant understood from the whole chat stays: the keyword analyzer
        // only fills contact details it left blank. Items never come from the keyword guess (it would swap the order
        // for whatever the latest words match, and the AI would read that guess back as its own); only a product the
        // buyer pointed at with a photo or a post fills an empty list.
        $previous = $conversation->extracted;

        if (! $startsRequest && ($previous['source'] ?? null) === 'assistant') {
            $extracted = [
                'phone' => $previous['phone'] ?? $extracted['phone'],
                'city' => $previous['city'] ?? $extracted['city'],
                'address' => $previous['address'] ?? $extracted['address'],
                'items' => ($previous['items'] ?? []) !== [] ? $previous['items'] : $hinted,
                'delivery' => $previous['delivery'] ?? null,
                'payment' => $previous['payment'] ?? null,
                'source' => 'assistant',
            ];
        }

        // An order just sent from the website says exactly what is ordered: it replaces whatever was understood before.
        $latest = $messages[array_key_last($messages)];
        $ordered = $latest['fromShop'] ? [] : $this->websiteOrder->items($latest['text']);

        if ($ordered !== []) {
            $extracted['items'] = $ordered;
        }

        $conversation->extracted = $extracted;

        // Everyone who writes is kept as a customer or potential customer, with the platform; new details fill blanks only.
        $conversation->customer_id = $this->leads->captureFromChat($conversation, $analysis->phone ?? $whatsappPhone, $analysis->city, $analysis->address)->id ?? $conversation->customer_id;
    }

    /**
     * Products the current request points at through a photo or a post, as order items.
     *
     * @return list<array{productId: int, name: string, size: string|null, color: string|null, quantity: int}>
     */
    private function hintedProducts(ChatConversation $conversation): array
    {
        $ids = collect($conversation->currentMessages())->pluck('productIds')->flatten()->filter()->unique()->values()->all();

        if ($ids === []) {
            return [];
        }

        return Product::query()->whereIn('id', $ids)->get(['id', 'name'])
            ->map(fn (Product $product): array => ['productId' => $product->id, 'name' => $product->name, 'size' => null, 'color' => null, 'quantity' => 1])
            ->values()
            ->all();
    }

    /**
     * Seconds the assistant still waits before answering. The pause (for a burst of messages to get one reply) counts
     * from when the buyer wrote, so a message that reached the app late (found by the inbox check) is answered at once.
     */
    private function replyWait(IncomingMessage $incoming): int
    {
        $elapsed = max(0, now()->getTimestamp() - $incoming->sentAt->getTimestamp());

        return max(0, (int) config('businessos.assistant.reply_delay') - $elapsed);
    }

    private function preview(IncomingMessage $incoming): string
    {
        $text = $incoming->text !== '' ? $incoming->text : '📎';

        return mb_strimwidth(preg_replace('/\s+/u', ' ', $text) ?? '', 0, 100, '…');
    }
}
