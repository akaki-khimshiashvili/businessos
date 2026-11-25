<?php

namespace App\Services\Assistant;

use App\Enums\ChatIntent;
use App\Enums\HandoffReason;
use App\Models\ChatConversation;
use App\Services\Chat\ChatPresenter;

/**
 * The assistant without an AI service: it answers questions with the same replies the team sees as suggestions
 * (live prices, stock, sizes, delivery), asks for missing order details, and passes everything else to a person.
 *
 * What it may do on its own (the owner's choice): answer questions and collect order details.
 * A person confirms orders, and handles returns and complaints.
 */
class RuleBasedChatAssistant implements ChatAssistant
{
    private const WHICH_ITEM = 'which_item';

    /** Below this, the analyzer is guessing: better a person than a wrong answer. */
    private const MIN_CONFIDENCE = 35;

    /**
     * "I want a person": Georgian, Georgian in Latin letters, English, Russian. Matched at the start of a word.
     */
    private const PERSON_WORDS = [
        'ოპერატორ', 'ადამიან', 'ცოცხალ', 'მენეჯერ', 'კონსულტანტ', 'თანამშრომელ',
        'operator', 'adamian', 'menejer',
        'human', 'real person', 'a person', 'agent', 'manager', 'representative', 'someone real', 'talk to someone',
        'оператор', 'человек', 'менеджер', 'консультант',
    ];

    public function __construct(private ChatPresenter $presenter) {}

    public function decide(ChatConversation $conversation): AssistantDecision
    {
        if (self::mentionsPerson($this->latestBuyerText($conversation))) {
            return AssistantDecision::handOff(HandoffReason::Requested);
        }

        if ($conversation->intent === ChatIntent::Return) {
            return AssistantDecision::handOff(HandoffReason::Return);
        }

        // A photo, story or post the products could not be matched to: ask once which item it is, then pass it on.
        if ($this->pointsAtUnknownItem($conversation)) {
            return $this->alreadyAsked($conversation, self::WHICH_ITEM)
                ? AssistantDecision::handOff(HandoffReason::Unsure)
                : new AssistantDecision(__('Thank you! Which item is it? Write its name, or send a link or a screenshot of the post.', [], $conversation->buyerLocale()), tag: self::WHICH_ITEM);
        }

        if ($conversation->confidence < self::MIN_CONFIDENCE) {
            return AssistantDecision::handOff(HandoffReason::Unsure);
        }

        ['reply' => $reply, 'missing' => $missing] = $this->presenter->draft($conversation);

        // Buying: ask for what is missing; once everything is there, a person confirms the order.
        if ($conversation->intent === ChatIntent::Order) {
            return $missing === [] ? AssistantDecision::handOff(HandoffReason::OrderReady) : AssistantDecision::answer($reply);
        }

        return trim($reply) === '' ? AssistantDecision::handOff(HandoffReason::Unsure) : AssistantDecision::answer($reply);
    }

    /**
     * The buyer just showed something (a photo, a story, a shared post) and no product was recognised in it or in the words.
     */
    private function pointsAtUnknownItem(ChatConversation $conversation): bool
    {
        if ($conversation->extracted['items'] !== []) {
            return false;
        }

        foreach ($this->latestBuyerMessages($conversation) as $message) {
            $showsPicture = collect($message['media'] ?? [])->contains(fn (array $media): bool => in_array($media['type'], ['image', 'sticker', 'video'], true));

            if ($showsPicture || in_array($message['context']['kind'] ?? null, ['story_reply', 'story_mention', 'post_share', 'reel_share'], true)) {
                return true;
            }
        }

        return false;
    }

    private function alreadyAsked(ChatConversation $conversation, string $tag): bool
    {
        return collect($conversation->currentMessages())->contains(fn (array $message): bool => ($message['assistantTag'] ?? null) === $tag);
    }

    /**
     * The buyer's messages since the shop last wrote.
     *
     * @return list<array{author: string|null, fromShop: bool, text: string, time: string|null, mid?: string, at?: string, attachment?: string, sentBy?: string, byAssistant?: bool, media?: list<array{id: string, type: string, path: string|null, mime: string|null}>, context?: array<string, mixed>, comment?: bool, productIds?: list<int>, matchedBy?: string, assistantTag?: string}>
     */
    private function latestBuyerMessages(ChatConversation $conversation): array
    {
        $messages = [];

        foreach (array_reverse($conversation->currentMessages()) as $message) {
            if ($message['fromShop']) {
                break;
            }

            $messages[] = $message;
        }

        return $messages;
    }

    /**
     * The buyer's messages since the shop last wrote: that is what is being answered.
     */
    private function latestBuyerText(ChatConversation $conversation): string
    {
        $texts = [];

        foreach (array_reverse($conversation->currentMessages()) as $message) {
            if ($message['fromShop']) {
                break;
            }

            $texts[] = $message['text'];
        }

        return mb_strtolower(implode("\n", $texts));
    }

    /**
     * Whether a text talks about reaching a person: a buyer asking for one, or an introduction telling them how.
     */
    public static function mentionsPerson(string $text): bool
    {
        $text = mb_strtolower($text);

        foreach (self::PERSON_WORDS as $word) {
            if (preg_match('/(?<!\p{L})'.preg_quote($word, '/').'/u', $text) === 1) {
                return true;
            }
        }

        return false;
    }
}
