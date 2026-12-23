<?php

namespace App\Services\Assistant;

use App\Models\ChatConversation;

/**
 * Which language to ask a clinic's patient for consent in: Georgian, English or Russian. Worked out here from letters
 * and common words, never by AI, because nothing may read the message before they agree. Nothing about it is stored.
 *
 * Georgian unless the message is clearly in English or Russian.
 */
final class PatientLanguage
{
    /** Georgian typed in Latin letters: whole words, and beginnings of longer ones. */
    private const GEORGIAN = '/(?<!\p{L})(?:(?:ra|sad|ar|ki|xo|ho|var|vin|rom|tu|magram|aris|kvira|orshabati|zeg)(?!\p{L})|(?:gamarj|gmadl|madlob|mind|msur|gir[sd]|ghir|rogor|ramden|rodis|sheidz|shegidz|shemidz|gtxov|gtkhov|kbil|tkiv|mtkiv|chacer|chawer|chatser|vizit|konsult[ai]|eqim|ekim|xval|khval|dges|dghes|fas[ie]|tavisupal|momcer|momwer|tanaxm|tanakhm|operatori|gaqv|gaqvt|mainteres))/u';

    private const ENGLISH = '/(?<!\p{L})(?:hi|hello|hey|the|are|you|your|have|how|what|where|when|which|who|can|could|would|does|do|my|it|this|there|for|with|and|please|price|much|want|need|would|book|appointment|doctor|tooth|teeth|pain|cost|today|tomorrow|thanks|thank|good|morning|evening|speak|english|yes|agree)(?!\p{L})/u';

    /**
     * The newest message that shows a language decides: "ok" or a phone number keeps the one before it.
     */
    public static function of(ChatConversation $conversation): string
    {
        foreach (array_reverse(array_slice($conversation->messages, $conversation->request_from)) as $message) {
            $locale = $message['fromShop'] ? null : self::detect($message['text']);

            if ($locale !== null) {
                return $locale;
            }
        }

        return 'ka';
    }

    /**
     * "ka", "en" or "ru"; null when the text shows none of them ("ok", a number, another language).
     */
    public static function detect(string $text): ?string
    {
        // A link says nothing about who sent it.
        $text = mb_strtolower((string) preg_replace('~https?://\S+|www\.\S+|\S+@\S+~iu', ' ', $text));
        $count = fn (string $pattern): int => (int) preg_match_all($pattern, $text);

        if ($count('/\p{Georgian}/u') > 0) {
            return 'ka';
        }

        $latin = $count('/\p{Latin}/u');
        $cyrillic = $count('/\p{Cyrillic}/u');

        if ($cyrillic > 0 && $cyrillic >= $latin) {
            // Georgian typed in Cyrillic letters or with the wrong keyboard on is rare: only our own answers are known that way.
            return 'ru';
        }

        $georgian = $count(self::GEORGIAN);
        $english = $count(self::ENGLISH);

        return match (true) {
            $georgian > 0 && $georgian >= $english => 'ka',
            $english > 0 => 'en',
            default => null,
        };
    }
}
