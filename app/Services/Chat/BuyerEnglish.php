<?php

namespace App\Services\Chat;

/**
 * Whether a buyer is writing in English. A chat's stored language is one keyword guess over all of its messages, and
 * Latin letters in a Georgian chat usually are Georgian ("ra girs?"), so English is recognised on its own here.
 */
class BuyerEnglish
{
    /**
     * Common English words that are not also words of Georgian typed in Latin letters ("is", "me", "am" are left out).
     */
    private const ENGLISH_WORDS = '/(?<![a-z])(the|are|you|your|have|has|how|what|where|when|which|who|can|could|would|does|do|my|it|this|that|there|for|with|and|of|hi|hello|hey|thanks|thank|please|price|much|want|need|deliver|delivery|ship|available|free|write|english|sorry|any|open|book|tomorrow|today|(?:mon|tues|wednes|thurs|fri|satur|sun)day|at(?= \d))(?![a-z])/';

    /**
     * Frequent words and stems of Georgian typed in Latin letters: one of them means the message is Georgian, whatever
     * English words are mixed in ("hello, ra girs?").
     */
    private const LATIN_GEORGIAN = '/(?<![a-z])((ra|sad|ki|ar|da|xo)(?![a-z])|aris|gamarjob|mind[ao]|zoma|fasi|g(h)?irs|gaqv|gvaqv|ramden|madlob|rogor|xart|shav|kaba|miwod|mitan|momitan|kurier|gtxov|rodis|sheidzl|momwer|salam|(?:x|kh)val|zeg(?![a-z]))|\d(?:\s?-?ze|is)(?![a-z])/';

    /**
     * Newest message first: the first one that shows a language decides, so "M" or a phone number keeps the language
     * of the message before it.
     *
     * @param  list<array{text: string, fromShop: bool}>  $messages
     */
    public static function isWrittenIn(array $messages): bool
    {
        foreach (array_reverse($messages) as $message) {
            if ($message['fromShop']) {
                continue;
            }

            $text = mb_strtolower($message['text']);

            // Another alphabet, or a Latin one with its own letters (Turkish, Azerbaijani, German…).
            if (preg_match('/(?!\p{Latin})\p{L}|[şğıəçöüñßäàéèêáíóúãõ]/u', $text) === 1) {
                return false;
            }

            if (preg_match(self::LATIN_GEORGIAN, $text) === 1) {
                return false;
            }

            if (preg_match(self::ENGLISH_WORDS, $text) === 1) {
                return true;
            }
        }

        return false;
    }
}
