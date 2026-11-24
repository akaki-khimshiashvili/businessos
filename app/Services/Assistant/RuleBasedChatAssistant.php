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
        if ($this->asksForPerson($this->latestBuyerText($conversation))) {
            return AssistantDecision::handOff(HandoffReason::Requested);
        }

        if ($conversation->intent === ChatIntent::Return) {
            return AssistantDecision::handOff(HandoffReason::Return);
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

    private function asksForPerson(string $text): bool
    {
        foreach (self::PERSON_WORDS as $word) {
            if (preg_match('/(?<!\p{L})'.preg_quote($word, '/').'/u', $text) === 1) {
                return true;
            }
        }

        return false;
    }
}
