<?php

namespace App\Services\Sms;

/**
 * How many billable messages a text is. GSM-7 text (Latin letters, digits, common punctuation) is 160 characters, or
 * 153 per part when it needs several; anything else, such as every Georgian letter, is UCS-2: 70, or 67 per part.
 */
final class Segments
{
    private const GSM_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    private const GSM_EXTENDED = "^{}\\[~]|€\f";

    public static function isGsm7(string $text): bool
    {
        foreach (mb_str_split($text) as $character) {
            if (! str_contains(self::GSM_BASIC, $character) && ! str_contains(self::GSM_EXTENDED, $character)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Characters as the network counts them: a UCS-2 pair for an emoji is 2, a GSM extension character is 2.
     */
    public static function length(string $text): int
    {
        if (! self::isGsm7($text)) {
            return (int) (strlen((string) mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')) / 2);
        }

        return array_sum(array_map(fn (string $character): int => str_contains(self::GSM_EXTENDED, $character) ? 2 : 1, mb_str_split($text)));
    }

    public static function count(string $text): int
    {
        $length = self::length($text);

        if ($length === 0) {
            return 1;
        }

        [$single, $part] = self::isGsm7($text) ? [160, 153] : [70, 67];

        return $length <= $single ? 1 : (int) ceil($length / $part);
    }
}
