<?php

namespace App\Services\Assistant;

use App\Enums\HandoffReason;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Services\Chat\BankTransferDetails;
use App\Services\Comments\CommentReplies;
use App\Services\Orders\OrderConfirmationMessage;

/**
 * Turns the assistant's decision into the message the buyer reads. Shared by real chats (AnswerChatAutomatically) and
 * the owner's test chat (TestBot), so both say exactly the same thing.
 */
class AssistantMessage
{
    /**
     * The words sent to the buyer, in their language: an introduction the first time the assistant speaks in this chat
     * (buyers must know they are talking to an assistant, and how to reach a person), a short note when it takes the chat
     * over from someone on the team (the buyer must know a person is no longer writing), the answer, and the handover note.
     */
    public function compose(ChatConversation $conversation, Shop $shop, AssistantDecision $decision): string
    {
        // The language Claude read in the buyer's message first: it knows Georgian typed in Latin letters is Georgian.
        $language = $conversation->assistantLocale() === 'ru' ? 'ru' : ($decision->language ?? $conversation->buyerLocale());
        $parts = [];
        $introduced = collect($conversation->messages)->contains(fn (array $message): bool => ($message['byAssistant'] ?? false) === true && ! in_array($message['assistantTag'] ?? null, [BankTransferDetails::TAG, OrderConfirmationMessage::TAG, CommentReplies::TAG], true));

        $reply = $decision->reply !== null ? self::withoutOfferToHelp($decision->reply) : null;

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
        // Not when the reply itself already says a person takes over: one closing line, not two.
        if (! $decision->teamTold && $decision->handoff?->buyerMessage() !== null && $decision->handoff !== $conversation->handoff_reason && ! self::saysTeamTakesOver($decision)) {
            $parts[] = __($decision->handoff->buyerMessage(), [], $language);
        }

        return trim(implode("\n\n", array_filter($parts, fn (?string $part): bool => $part !== null && trim($part) !== '')));
    }

    /**
     * Whether the assistant's own reply already tells the buyer that the team or a person takes the chat over. The order
     * confirmation line is always added: it is not a handover but the next step of the order.
     */
    public static function saysTeamTakesOver(AssistantDecision $decision): bool
    {
        if ($decision->reply === null || $decision->handoff === HandoffReason::OrderReady) {
            return false;
        }

        return preg_match('/(გუნდ|გადავცე|გადავცემ|გადავცა|ადამიანი|ოპერატორ|\b(?:team|passing|passed|person|colleague|staff)\b|команд|передал|передаю|оператор|человек|сотрудник)/iu', $decision->reply) === 1;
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
     * The reply without "How can I help?" in front of its answer: the buyer already asked their question. The small model
     * copies that line from the rule for a bare greeting. A reply that is nothing but the greeting and the offer stays.
     */
    public static function withoutOfferToHelp(string $reply): string
    {
        $greeting = '(?:გამარჯობა|გაგიმარჯოთ|სალამი|hello|hi|hey|здравствуйте|привет)(?![\p{L}])[^.!?\n]{0,30}?[!.,]*\s*';
        $offer = '(?:(?:რით|როგორ|რაში)\s+შემიძლია\s+(?:დაგეხმაროთ|დაგეხმარო)|how\s+(?:can|may)\s+i\s+(?:help|assist)(?:\s+you)?(?:\s+today)?|чем\s+(?:я\s+)?(?:могу\s+)?(?:вам\s+)?помочь)';

        if (preg_match('/^(\s*(?:'.$greeting.')?)'.$offer.'[?!.]*(?:\s*\p{Extended_Pictographic}\x{FE0F}?)*\s*(.+)$/isu', $reply, $match) !== 1 || preg_match('/\p{L}/u', $match[2]) !== 1) {
            return $reply;
        }

        return $match[1].$match[2];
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
}
