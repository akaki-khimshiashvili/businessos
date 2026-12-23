<?php

namespace App\Services\Assistant;

/**
 * A patient's name as it is stored: wholly in one script. A name written half in Georgian and half in Latin letters
 * ("nana ბერიძე") is put wholly into Georgian; a name written wholly in Latin letters is kept as the buyer wrote it.
 * Lead-in words ("saxeli", "my name is") are not part of the name.
 */
class PatientName
{
    /** Latin letters (longest first) and the Georgian letter they stand for. */
    private const LATIN = [
        'shch' => 'შჩ', 'sh' => 'შ', 'ch' => 'ჩ', 'zh' => 'ჟ', 'kh' => 'ხ', 'gh' => 'ღ', 'dz' => 'ძ', 'ts' => 'ც', 'th' => 'თ',
        'a' => 'ა', 'b' => 'ბ', 'g' => 'გ', 'd' => 'დ', 'e' => 'ე', 'v' => 'ვ', 'z' => 'ზ', 't' => 'ტ', 'i' => 'ი', 'k' => 'კ',
        'l' => 'ლ', 'm' => 'მ', 'n' => 'ნ', 'o' => 'ო', 'p' => 'პ', 'r' => 'რ', 's' => 'ს', 'u' => 'უ', 'f' => 'ფ', 'q' => 'ქ',
        'j' => 'ჯ', 'h' => 'ჰ', 'c' => 'ც', 'w' => 'წ', 'x' => 'ხ', 'y' => 'ი',
    ];

    private const LEAD_IN = '/^\s*(?:(?:chemi\s+)?(?:saxeli|sakheli|name)|my\s+name\s+is|i\s+am|i\'m|ჩემი\s+სახელია|სახელი|მე\s+ვარ|меня\s+зовут)\s*[:\-]?\s+/iu';

    public static function clean(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $name = trim((string) preg_replace(self::LEAD_IN, '', $name));

        if ($name === '' || preg_match('/\p{Georgian}/u', $name) !== 1 || preg_match('/[a-z]/i', $name) !== 1) {
            return $name;
        }

        return (string) preg_replace_callback('/[a-z]+/i', fn (array $match): string => self::georgian($match[0]), $name);
    }

    /**
     * The name as the patient wrote it in Cyrillic, when the model passed it on in another script ("Anna Petrova" or
     * "ანა პეტროვა" for "Анна Петрова"): the one run of capitalised Cyrillic words, as many as the name has, in their words.
     * A name that already has Cyrillic, or words that hold no such single run, stays as it is.
     */
    public static function asWritten(string $name, string $text): string
    {
        if ($name === '' || preg_match('/\p{Cyrillic}/u', $name) === 1) {
            return $name;
        }

        $count = count(preg_split('/\s+/u', $name) ?: []);

        if ($count < 2) {
            return $name;
        }

        $word = '\p{Lu}\p{Cyrillic}+(?:-\p{Lu}?\p{Cyrillic}+)*';

        preg_match_all('/(?<![\p{L}-])'.$word.'(?:[ ]'.$word.'){'.($count - 1).'}(?![\p{L}-])/u', $text, $found);

        return count(array_unique($found[0])) === 1 ? $found[0][0] : $name;
    }

    /**
     * Whether two names are the same said aloud, one in Georgian letters and one in Latin ("ნიკა ბერიძე", "Nika Beridze").
     * Latin has one letter for some Georgian pairs (თ and ტ, ქ and კ): those count as the same.
     */
    public static function soundsLike(string $one, string $other): bool
    {
        if ((preg_match('/\p{Georgian}/u', $one) === 1) === (preg_match('/\p{Georgian}/u', $other) === 1)) {
            return false;
        }

        $sound = function (string $name): string {
            $name = trim((string) preg_replace('/\s+/u', ' ', $name));
            $name = (string) preg_replace_callback('/[a-z]+/i', fn (array $match): string => self::georgian($match[0]), $name);

            return strtr($name, ['ტ' => 'თ', 'კ' => 'ქ', 'ყ' => 'ქ', 'პ' => 'ფ', 'ჭ' => 'ჩ', 'წ' => 'ც', 'ღ' => 'გ', 'ჟ' => 'ზ']);
        };

        return $sound($one) !== '' && $sound($one) === $sound($other);
    }

    private static function georgian(string $latin): string
    {
        $latin = strtolower($latin);
        $result = '';

        for ($index = 0; $index < strlen($latin);) {
            foreach ([4, 2, 1] as $length) {
                $piece = substr($latin, $index, $length);

                if (isset(self::LATIN[$piece]) && strlen($piece) === $length) {
                    $result .= self::LATIN[$piece];
                    $index += $length;

                    continue 2;
                }
            }

            $result .= $latin[$index];
            $index++;
        }

        return $result;
    }
}
