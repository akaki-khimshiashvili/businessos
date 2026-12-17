<?php

namespace App\Jobs;

use App\Enums\ChatStatus;
use App\Enums\HandoffReason;
use App\Events\ChatUpdated;
use App\Models\AssistantQuestion;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Notifications\ChatHandoffNotification;
use App\Services\Assistant\AssistantAllowance;
use App\Services\Assistant\AssistantDecision;
use App\Services\Assistant\ChatAssistant;
use App\Services\Assistant\RuleBasedChatAssistant;
use App\Services\Catalog\StockRequests;
use App\Services\Channels\ChannelReplySender;
use App\Services\Channels\MetaApiException;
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
 * Queued a few seconds after the buyer writes, once per chat: messages that arrive meanwhile are answered together.
 * Before answering it checks the chat is still the assistant's (the owner may have turned it off, someone may have
 * taken over or already replied). When the assistant hands over, the buyer is told, the chat moves to "Needs a person"
 * and the team is notified.
 */
class AnswerChatAutomatically implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 120;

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

        $currentShop->runAs($shop, function () use ($conversation, $shop, $assistant, $sender, $allowance, $stockRequests): void {
            $conversation->load('channelConnection');

            if (! $this->isAssistantsTurn($conversation, $shop)) {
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

            // Another page's post, reel or story: the assistant speaks only for this business's own, so a person answers.
            $decision = $this->asksAboutSomeoneElsesPost($conversation)
                ? AssistantDecision::handOff(HandoffReason::Unsure)
                : $assistant->decide($conversation);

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

            if ($conversation->status !== ChatStatus::Open || ! $conversation->assistantMayAnswer() || $conversation->personWroteRecently()) {
                return;
            }

            $text = $this->message($conversation, $shop, $decision);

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
            && ($message['assistantTag'] ?? null) !== OrderConfirmationMessage::TAG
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
            $sender->send($conversation, __($note, [], $conversation->buyerLocale()), sender: null, byAssistant: true);
        } catch (MetaApiException $exception) {
            Log::warning('Assistant handover note failed', ['conversation' => $conversation->id, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * The words sent to the buyer, in their language: an introduction the first time the assistant speaks in this chat
     * (buyers must know they are talking to an assistant, and how to reach a person), a short note when it takes the chat
     * over from someone on the team (the buyer must know a person is no longer writing), the answer, and the handover note.
     */
    private function message(ChatConversation $conversation, Shop $shop, AssistantDecision $decision): string
    {
        // The language Claude read in the buyer's message first: it knows Georgian typed in Latin letters is Georgian.
        $language = $decision->language ?? $conversation->buyerLocale();
        $parts = [];
        $introduced = collect($conversation->messages)->contains(fn (array $message): bool => ($message['byAssistant'] ?? false) === true && ! in_array($message['assistantTag'] ?? null, [BankTransferDetails::TAG, OrderConfirmationMessage::TAG], true));

        $reply = $decision->reply;

        if ($reply !== null && ! $introduced && $shop->assistantIntro() === null) {
            // No first message written by the owner: one short line saying who is answering, then the assistant's own
            // words as they are, greeting included.
            if (! $shop->assistantIntroIsOff()) {
                $parts[] = __('This is the autoresponder of :shop.', ['shop' => $shop->name], $language);
            }
        } elseif ($reply !== null && ! $introduced) {
            $parts[] = $this->introduction($shop->assistantIntro(), $language);
            $reply = self::withoutGreeting($reply);
        } elseif ($reply !== null && $conversation->isAiTakingOver()) {
            // Always the built-in line: the owner's own introduction is written for a first contact.
            $parts[] = __('I am the automatic assistant of :shop and I will continue this chat. Write “operator” any time to talk to a person.', ['shop' => $shop->name], $language);
            $reply = self::withoutGreeting($reply);
        }

        $parts[] = $reply !== null ? self::tidyEmoji($reply) : null;

        // Said once: the buyer already heard it when the chat was handed over for this reason.
        if ($decision->handoff?->buyerMessage() !== null && $decision->handoff !== $conversation->handoff_reason) {
            $parts[] = __($decision->handoff->buyerMessage(), [], $language);
        }

        return trim(implode("\n\n", array_filter($parts, fn (?string $part): bool => $part !== null && trim($part) !== '')));
    }

    /**
     * The reply without its own greeting ("გამარჯობა!", "Hi Nino,"), for when the line before it already introduces the
     * assistant. A name after it goes too, but only when punctuation closes the greeting; otherwise only the greeting word
     * itself, so the rest of the sentence ("გამარჯობა რით შემიძლია დაგეხმაროთ?") is never cut in the middle of a word.
     */
    private static function withoutGreeting(string $reply): string
    {
        return preg_replace('/^\s*(გამარჯობა|გაგიმარჯოთ|სალამი|hello|hi|hey|здравствуйте|привет)(?![\p{L}])(?:\s+[\p{L}\-]{1,20}\s*[!.,]|\s*[!.,]?)\s*/iu', '', $reply, 1) ?? $reply;
    }

    /**
     * Emojis only at the end of a line, and only the friendly ones the shop uses: 🙂 reads as cold, so it becomes 😊, and an
     * emoji at the start of a line (often left over after the greeting is dropped) is removed.
     */
    public static function tidyEmoji(string $text): string
    {
        $text = str_replace('🙂', '😊', $text);

        return (string) preg_replace('/^[ \t]*[\p{Extended_Pictographic}\x{FE0F}\x{200D}][\p{Extended_Pictographic}\x{FE0F}\x{200D} \t]*(?=\S)/mu', '', $text);
    }

    /**
     * The owner's own first message. One that does not say how to reach a person gets one short line added.
     */
    private function introduction(string $custom, string $language): string
    {
        return RuleBasedChatAssistant::mentionsPerson($custom)
            ? $custom
            : $custom."\n".__('Write “operator” any time to talk to a person.', [], $language);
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
        if ($conversation->handoff_reason === HandoffReason::OrderReady) {
            $conversation->handoff_reason = null;
            $conversation->handoff_at = null;
        }

        $conversation->handOff($reason);
        $conversation->save();

        ChatUpdated::dispatch($conversation->shop_id, $conversation->id);
        Notification::send(Shop::query()->findOrFail($conversation->shop_id)->recipients(), new ChatHandoffNotification($conversation));
    }
}
