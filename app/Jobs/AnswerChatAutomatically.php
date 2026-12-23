<?php

namespace App\Jobs;

use App\Enums\ChatStatus;
use App\Enums\HandoffReason;
use App\Events\ChatUpdated;
use App\Models\AssistantQuestion;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Notifications\ChatHandoffNotification;
use App\Services\Assistant\AssistantAllowance;
use App\Services\Assistant\AssistantDecision;
use App\Services\Assistant\AssistantMessage;
use App\Services\Assistant\ChatAssistant;
use App\Services\Assistant\ChatConsentGate;
use App\Services\Assistant\PatientLanguage;
use App\Services\Assistant\RuleBasedChatAssistant;
use App\Services\Catalog\StockRequests;
use App\Services\Channels\ChannelReplySender;
use App\Services\Channels\MetaApiException;
use App\Services\Channels\WebhookHealth;
use App\Services\Chat\BankTransferDetails;
use App\Services\Chat\LeadScoring;
use App\Services\Health\Alerter;
use App\Services\Orders\OrderConfirmationMessage;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * The AI assistant answers a buyer's direct messages in an imported chat (never comments under posts).
 *
 * Queued once per chat and written once the buyer has been quiet for a few seconds: messages that arrive meanwhile are
 * answered together.
 * Before answering it checks the chat is still the assistant's (the owner may have turned it off, someone may have
 * taken over or already replied). When the assistant hands over, the buyer is told, the chat moves to "Needs a person"
 * and the team is notified.
 */
class AnswerChatAutomatically implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 120;

    /** Tag of the holding message sent to a buyer who writes while the chat waits for a person. */
    public const HOLD_TAG = 'handoff_hold';

    /** A buyer who keeps writing to a chat waiting for a person is told this at most once in this many minutes. */
    public const HOLD_MINUTES = 30;

    /** When this reply was first ready to be written (unix time), carried along while the buyer keeps writing. */
    public ?int $waitingSince = null;

    public function __construct(public int $conversationId) {}

    public function uniqueId(): string
    {
        return (string) $this->conversationId;
    }

    public function handle(ChatAssistant $assistant, ChannelReplySender $sender, CurrentShop $currentShop, AssistantAllowance $allowance, StockRequests $stockRequests): void
    {
        $conversation = ChatConversation::withoutGlobalScope(ShopScope::class)->find($this->conversationId);
        $shop = $conversation !== null ? Shop::query()->find($conversation->shop_id) : null;

        if ($conversation === null || $shop === null) {
            return;
        }

        if ($this->waitsForMore($conversation)) {
            return;
        }

        $currentShop->runAs($shop, function () use ($conversation, $shop, $assistant, $sender, $allowance, $stockRequests): void {
            $conversation->load('channelConnection');

            if ($this->passesDeletionRequest($conversation, $shop)) {
                return;
            }

            if (! $this->isAssistantsTurn($conversation, $shop)) {
                $this->sendHoldingNote($conversation, $shop, $sender);

                return;
            }

            // Someone from the team wrote a moment ago (their message may have arrived after this reply was queued): the
            // buyer is talking to them, so the assistant stays quiet.
            if ($conversation->personWroteRecently()) {
                $this->handOff($conversation, HandoffReason::TakenOver);

                return;
            }

            // The account was disconnected or needs logging in again: a person has to answer in the app.
            if (! $conversation->canReplyInApp()) {
                $this->handOff($conversation, HandoffReason::Failed);

                return;
            }

            // No AI replies left (the month's and the extra ones): the assistant stops at once, even mid-chat. A buyer it
            // was already talking to is told a person carries on.
            if (! $allowance->hasRepliesLeft($shop)) {
                if ($conversation->ai_replies > 0) {
                    $this->sendHandoffNote($conversation, $sender, (string) HandoffReason::TooManyMessages->buyerMessage());
                }

                $this->handOff($conversation, HandoffReason::AllowanceUsed);

                return;
            }

            // One buyer who keeps writing does not get unlimited AI replies: past the limit a person takes over.
            if ($this->reachedReplyLimit($conversation)) {
                $this->sendHandoffNote($conversation, $sender, (string) HandoffReason::TooManyMessages->buyerMessage());
                $this->handOff($conversation, HandoffReason::TooManyMessages);

                return;
            }

            // A clinic's patient has not agreed to the AI reading their messages: nothing of this chat goes to it.
            $consent = app(ChatConsentGate::class);
            $agreed = $consent->allows($shop, $conversation);

            if (! $agreed || $consent->appliesTo($shop)) {
                try {
                    $reason = $agreed ? null : $consent->askOrPass($conversation, $shop);
                    $done = ! $agreed || $consent->askWhatTheyNeed($conversation, $shop);
                } catch (MetaApiException $exception) {
                    Log::warning('Consent question could not be sent', ['conversation' => $conversation->id, 'error' => $exception->getMessage()]);
                    $this->handOff($conversation, HandoffReason::Failed);

                    return;
                }

                if ($reason !== null) {
                    $this->handOff($conversation, $reason);
                }

                if ($done) {
                    return;
                }
            }

            // Another page's post, reel or story: the assistant speaks only for this business's own, so a person answers.
            $decision = $this->asksAboutSomeoneElsesPost($conversation)
                ? AssistantDecision::handOff(HandoffReason::Unsure)
                : $this->withoutStrayHandoff($conversation, $shop, $assistant->decide($conversation));

            // How interested the buyer is, from the same answer. A handover already tells the team, so no second alert.
            if ($decision->lead !== null && $conversation->customer_id !== null) {
                app(LeadScoring::class)->signal($conversation->customer_id, $decision->lead['level'], $decision->lead['reason'], $conversation, notify: $decision->handoff === null);
            }

            // The assistant read the whole chat: its understanding of the order replaces the analyzer's keyword guess
            // (and is kept when the buyer writes again, see ChannelMessageIngestor::analyse).
            if ($decision->order !== null) {
                $conversation->extracted = [...$decision->order, 'source' => 'assistant'];
                $conversation->save();
            }

            // Writing the reply takes a while: someone from the team may have stepped in meanwhile (taken the chat over,
            // written to the buyer, finished or blocked it). Then nothing goes out.
            $conversation->refresh()->load('channelConnection');

            if ($conversation->status !== ChatStatus::Open || ! $conversation->assistantMayAnswer() || $conversation->personWroteRecently() || ! $consent->allows($shop, $conversation)) {
                return;
            }

            $text = app(AssistantMessage::class)->compose($conversation, $shop, $decision);

            // The buyer wants a size that is sold out: the reply also asks whether they want a reminder when it is back.
            $offer = $text !== '' && $decision->handoff === null && $shop->isShop() ? $stockRequests->reminderOffer($conversation) : null;

            if ($offer !== null) {
                $text .= "\n\n".$offer['text'];
            }

            if ($text !== '') {
                try {
                    $sender->send($conversation, $text, sender: null, byAssistant: true, assistantTag: $decision->tag);
                } catch (MetaApiException $exception) {
                    app(Alerter::class)->raise('ai.reply_failed', 'warning', 'AI replies could not be sent to Instagram / Facebook',
                        $exception->getMessage()."\nThe chats were handed to the shops' teams.", ['conversation' => $conversation->id], $conversation->shop_id);
                    $this->handOff($conversation, HandoffReason::Failed);

                    return;
                }

                // Only this column: the sender already saved the message on a fresh copy of the chat.
                $conversation->increment('ai_replies');

                // An answer the assistant wrote counts as one of the shop's AI replies (a handover-only text does not).
                if ($decision->reply !== null) {
                    $allowance->record($conversation, $shop);
                }

                if ($offer !== null) {
                    $stockRequests->markOffered($offer['requests']);
                }

                $this->sendPhotos($conversation, $sender, $decision);
            }

            // The assistant did not know the answer: the owner can write it on Shop details, for next time.
            if ($decision->handoff === HandoffReason::Unsure && $shop->isShop()) {
                $this->keepQuestion($conversation);
            }

            // A clinic or AI responder sees these grouped by topic, and answers a topic with an AI knowledge entry.
            if ($decision->handoff === HandoffReason::Unsure && ! $shop->isShop()) {
                GroupUnansweredQuestion::dispatch($conversation->id, $shop->id);
            }

            if ($decision->handoff !== null) {
                $this->handOff($conversation, $decision->handoff);
            }
        });

        // Whatever the assistant did (or did not) say, a buyer paying by transfer gets the bank details.
        $currentShop->runAs($shop, fn () => app(BankTransferDetails::class)->sendIfOwed($conversation, $shop));
    }

    /**
     * The buyer wrote a moment ago and may be in the middle of a thought: looks again once they have been quiet for long
     * enough, counted from their last message. Returns whether it does.
     */
    private function waitsForMore(ChatConversation $conversation): bool
    {
        $quiet = (int) config('businessos.assistant.reply_delay');
        $last = $conversation->last_buyer_message_at;

        // Run directly (or on the "sync" queue) there is no later.
        if ($quiet < 1 || $last === null || $this->job === null || $this->job->getConnectionName() === 'sync') {
            return false;
        }

        $since = $this->waitingSince ?? now()->getTimestamp();

        if (now()->getTimestamp() - $since >= (int) config('businessos.assistant.reply_delay_max')) {
            return false;
        }

        $quietAt = $last->copy()->addSeconds($quiet);
        $wait = (int) ceil(now()->diffInSeconds($quietAt));

        // Meta does not deliver this account's messages by itself: whether they wrote more is known only from an inbox
        // check made after the quiet seconds.
        if ($wait <= 0) {
            $connection = ChannelConnection::withoutGlobalScope(ShopScope::class)->find($conversation->channel_connection_id);

            if ($connection === null || app(WebhookHealth::class)->delivers($connection) || $connection->messages_checked_at?->gte($quietAt)) {
                return false;
            }
        }

        $next = new self($this->conversationId);
        $next->waitingSince = $since;
        dispatch($next)->delay(now()->addSeconds(max(1, $wait)));

        return true;
    }

    /**
     * Still open, still with the assistant, the owner still has it on, and the buyer's last direct message is waiting
     * for an answer (comments under posts are for the team, so they do not count).
     */
    private function isAssistantsTurn(ChatConversation $conversation, Shop $shop): bool
    {
        $last = collect($conversation->messages)->reject(fn (array $message): bool => ($message['comment'] ?? false) === true)->last();

        return $shop->aiRepliesEnabled()
            && $conversation->status === ChatStatus::Open
            && $conversation->assistantMayAnswer()
            && $last !== null
            && ! $last['fromShop'];
    }

    /**
     * A clinic's patient asked for their data to be deleted, while the assistant has the chat or it waits for a person:
     * they are told, and the team sees that reason above any other. Someone from the team already in the chat reads it themselves.
     */
    private function passesDeletionRequest(ChatConversation $conversation, Shop $shop): bool
    {
        if (! $shop->aiRepliesEnabled() || $conversation->status !== ChatStatus::Open || $conversation->personWroteRecently() || ! $conversation->canReplyInApp()
            || (! $conversation->assistantMayAnswer() && ! $conversation->isWaitingForPerson())) {
            return false;
        }

        try {
            if (! app(ChatConsentGate::class)->passDeletionRequest($conversation, $shop)) {
                return false;
            }
        } catch (MetaApiException $exception) {
            Log::warning('Deletion request note could not be sent', ['conversation' => $conversation->id, 'error' => $exception->getMessage()]);
        }

        $this->handOff($conversation, HandoffReason::DeleteData);

        return true;
    }

    /**
     * The chat waits for a person and the buyer wrote again: one short holding message, at most once per HOLD_MINUTES. The
     * assistant does not answer (the team owns the chat), and nothing is said to a buyer whose last message is a comment
     * or that the team already answered.
     */
    private function sendHoldingNote(ChatConversation $conversation, Shop $shop, ChannelReplySender $sender): void
    {
        $last = collect($conversation->messages)->reject(fn (array $message): bool => ($message['comment'] ?? false) === true)->last();

        if (! $shop->aiRepliesEnabled() || $conversation->status !== ChatStatus::Open || ! $conversation->isWaitingForPerson() || $conversation->personWroteRecently() || $last === null || $last['fromShop'] || ! $conversation->canReplyInApp()) {
            return;
        }

        $recently = collect($conversation->messages)->contains(fn (array $message): bool => ($message['assistantTag'] ?? null) === self::HOLD_TAG
            && isset($message['at']) && CarbonImmutable::parse($message['at'])->greaterThan(now()->subMinutes(self::HOLD_MINUTES)));

        if ($recently) {
            return;
        }

        // A patient who has not agreed yet keeps the language the consent question came in.
        $locale = app(ChatConsentGate::class)->allows($shop, $conversation) ? $conversation->assistantLocale() : PatientLanguage::of($conversation);

        try {
            $sender->send($conversation, __('Our team has your message and will reply soon.', [], $locale), sender: null, byAssistant: true, assistantTag: self::HOLD_TAG);
        } catch (MetaApiException $exception) {
            Log::warning('Assistant holding note failed', ['conversation' => $conversation->id, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * A handover the buyer did not cause: "asked for a person" after an ordinary answer, when the buyer never mentioned
     * one (only in a shop or responder: in a clinic or appointments business a "requested" handover is a booking the team takes), and "unsure" for a message with no words at all (an emoji). The answer stays, the handover goes.
     */
    private function withoutStrayHandoff(ChatConversation $conversation, Shop $shop, AssistantDecision $decision): AssistantDecision
    {
        $latest = collect($conversation->currentMessages())->reverse()->first(fn (array $message): bool => ! $message['fromShop'] && trim($message['text']) !== '');
        $text = (string) ($latest['text'] ?? '');

        if (($shop->isShop() || $shop->isResponder()) && $decision->handoff === HandoffReason::Requested && $decision->reply !== null && ! AssistantMessage::saysTeamTakesOver($decision) && ! RuleBasedChatAssistant::mentionsPerson($text)) {
            return $decision->withoutHandoff();
        }

        if ($decision->handoff === HandoffReason::Unsure && $text !== '' && preg_match('/[\p{L}\p{N}]/u', $text) !== 1) {
            return $decision->withoutHandoff();
        }

        return $decision;
    }

    /**
     * Whether a message still waiting for an answer shares or links a post that is not the business's own (see MessageEnricher).
     */
    private function asksAboutSomeoneElsesPost(ChatConversation $conversation): bool
    {
        foreach (array_reverse($conversation->currentMessages()) as $message) {
            if ($message['fromShop']) {
                return false;
            }

            if (($message['context']['foreign'] ?? false) === true || ($conversation->quotedBy($message)['context']['foreign'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keeps the buyer's latest message as a question for the owner, once per wording and up to a number per shop.
     * A photo or a voice message without words is not a question the owner can answer.
     */
    private function keepQuestion(ChatConversation $conversation): void
    {
        $latest = collect($conversation->messages)->last(fn (array $message): bool => ! $message['fromShop'] && ($message['comment'] ?? false) !== true);
        $question = trim(mb_substr(trim((string) ($latest['text'] ?? '')), 0, AssistantQuestion::MAX_CHARS));

        if ($question === '' || AssistantQuestion::query()->where('question', $question)->exists()) {
            return;
        }

        AssistantQuestion::query()->create(['chat_conversation_id' => $conversation->id, 'question' => $question]);

        $overflow = AssistantQuestion::query()->latest('id')->skip(AssistantQuestion::MAX_PER_SHOP)->take(AssistantQuestion::MAX_PER_SHOP)->pluck('id');

        if ($overflow->isNotEmpty()) {
            AssistantQuestion::query()->whereKey($overflow->all())->delete();
        }
    }

    /**
     * The photos the buyer asked for, after the reply. They are not counted as replies, and one that fails does not hand the chat over.
     */
    private function sendPhotos(ChatConversation $conversation, ChannelReplySender $sender, AssistantDecision $decision): void
    {
        foreach (Product::query()->whereIn('id', $decision->photos)->whereNotNull('image_path')->get() as $product) {
            try {
                $sender->sendPhoto($conversation, $product);
            } catch (MetaApiException $exception) {
                Log::warning('Assistant photo could not be sent', ['conversation' => $conversation->id, 'product' => $product->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    /**
     * Whether the assistant already answered this buyer as often as allowed: in this chat session (since the team last
     * pressed "Finished"), or in the last 24 hours across sessions. One conversation is kept per buyer, so its messages
     * are everything the assistant said to them.
     */
    private function reachedReplyLimit(ChatConversation $conversation): bool
    {
        // Someone from the team handed the chat back on purpose ("Let AI answer"): the limits start again from there.
        $resumedAt = $conversation->ai_resumed_at;
        $isReply = fn (array $message): bool => ($message['byAssistant'] ?? false) === true
            && ! in_array($message['assistantTag'] ?? null, [OrderConfirmationMessage::TAG, self::HOLD_TAG], true)
            && ($resumedAt === null || (isset($message['at']) && CarbonImmutable::parse($message['at'])->greaterThan($resumedAt)));
        $inSession = collect($conversation->currentMessages())->filter($isReply)->count();
        $inLastDay = collect($conversation->messages)
            ->filter(fn (array $message): bool => $isReply($message) && isset($message['at']) && CarbonImmutable::parse($message['at'])->greaterThan(now()->subDay()))
            ->count();

        return $inSession >= (int) config('businessos.assistant.max_replies_per_session')
            || $inLastDay >= (int) config('businessos.assistant.max_replies_per_day');
    }

    /**
     * Tells the buyer, in their language, that a person will answer. A failed send changes nothing: the chat is handed over anyway.
     */
    private function sendHandoffNote(ChatConversation $conversation, ChannelReplySender $sender, string $note): void
    {
        try {
            $sender->send($conversation, __($note, [], $conversation->assistantLocale()), sender: null, byAssistant: true);
        } catch (MetaApiException $exception) {
            Log::warning('Assistant handover note failed', ['conversation' => $conversation->id, 'error' => $exception->getMessage()]);
        }
    }

    private function handOff(ChatConversation $conversation, HandoffReason $reason): void
    {
        $conversation->refresh();

        // Already handed over for this reason (a finished order the assistant kept answering about): the team knows.
        if ($conversation->handoff_reason === $reason) {
            return;
        }

        // A finished order the assistant kept answering about, and now something new (a person asked for, a return, a
        // question it cannot answer): that is the reason the team needs to see, and the assistant stops answering.
        // Asking for their data to be deleted is a request of its own too.
        if ($conversation->handoff_reason === HandoffReason::OrderReady || $reason === HandoffReason::DeleteData) {
            $conversation->handoff_reason = null;
            $conversation->handoff_at = null;
        }

        $conversation->handOff($reason);
        $conversation->save();

        ChatUpdated::dispatch($conversation->shop_id, $conversation->id);
        Notification::send(Shop::query()->findOrFail($conversation->shop_id)->recipients(), new ChatHandoffNotification($conversation));
    }
}
