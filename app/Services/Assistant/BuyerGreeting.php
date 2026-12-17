<?php

namespace App\Services\Assistant;

/**
 * "გამარჯობა! რას ყიდით?" is a question, but the small model often sees the hello and answers only "Hi! How can I help?".
 * So the hello is taken off before the model reads the message, and a reply that is nothing but that line is caught.
 */
class BuyerGreeting
{
    private const HELLO = 'გამარჯობათ?|გაგიმარჯოთ|სალამი|(?:დილა|საღამო) მშვიდობისა|g?amarjobat?|salami|salam|hello|hi|hey|здравствуйте|привет';

    private const OFFER = '(?:(?:რით|როგორ|რაში)\s+შემიძლია\s+(?:დაგეხმაროთ|დაგეხმარო)|how\s+(?:can|may)\s+i\s+(?:help|assist)(?:\s+you)?(?:\s+today)?|чем\s+(?:я\s+)?(?:могу\s+)?(?:вам\s+)?помочь)';

    private const HOW_ARE_YOU = '/როგორ\s+(?:ხართ|ხარ(?!\p{L})|ბრძანდებით)|rogor\s+[xk]h?ar|how\s+are\s+you|как\s+(?:дела|вы)/iu';

    /**
     * The message without the greeting it starts with. A message that is only a greeting stays as it is.
     */
    public static function without(string $text): string
    {
        $rest = preg_replace('/^(?:[\s\p{P}\p{S}]*(?:'.self::HELLO.')(?!\p{L}))+[\s\p{P}\p{S}]*/iu', '', $text);

        return is_string($rest) && preg_match('/[\p{L}\p{N}]/u', $rest) === 1 ? $rest : $text;
    }

    /**
     * Whether the reply only greets back and offers help, although the buyer's message already asked something.
     */
    public static function leftUnanswered(?string $reply, string $buyerText): bool
    {
        if ($reply === null || preg_match('/^[\s\p{P}\p{S}]*(?:(?:'.self::HELLO.')[^.!?\n]{0,30}?[!.,\s]*)?'.self::OFFER.'[\s\p{P}\p{S}]*$/iu', $reply) !== 1) {
            return false;
        }

        $asked = trim(implode("\n", array_map(self::without(...), explode("\n", $buyerText))));
        $onlyGreeted = preg_match('/^[\s\p{P}\p{S}]*(?:(?:'.self::HELLO.')[\s\p{P}\p{S}]*)*$/iu', $asked) === 1;

        if ($onlyGreeted || preg_match(self::HOW_ARE_YOU, $asked) === 1) {
            return false;
        }

        return str_contains($asked, '?') || count(preg_split('/\s+/u', $asked) ?: []) >= 2;
    }
}
