<?php

namespace App\Support;

/**
 * GEL amounts are stored as integer tetri (1 GEL = 100 tetri).
 *
 * parse() accepts what people type or what spreadsheets contain:
 * "25", "25.5", "25,50", "1 250,00", "1,250.00", "₾ 25", "25 ლარი", 25.5.
 */
class Money
{
    public static function parse(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value * 100 : null;
        }

        if (is_float($value)) {
            return $value >= 0 ? (int) round($value * 100) : null;
        }

        if (! is_string($value)) {
            return null;
        }

        $cleaned = preg_replace('/[^\d.,\-]/u', '', $value) ?? '';

        if ($cleaned === '' || str_contains($cleaned, '-')) {
            return null;
        }

        $lastDot = strrpos($cleaned, '.');
        $lastComma = strrpos($cleaned, ',');

        if ($lastDot !== false && $lastComma !== false) {
            // Whichever separator comes last is the decimal one; the other groups thousands.
            $decimal = $lastDot > $lastComma ? '.' : ',';
            $thousands = $decimal === '.' ? ',' : '.';
            $cleaned = str_replace([$thousands, $decimal], ['', '.'], $cleaned);
        } elseif ($lastComma !== false) {
            // A lone comma followed by 1–2 digits is a decimal comma ("25,50"); otherwise it groups thousands.
            $cleaned = preg_match('/,\d{1,2}$/', $cleaned) === 1 && substr_count($cleaned, ',') === 1
                ? str_replace(',', '.', $cleaned)
                : str_replace(',', '', $cleaned);
        } elseif ($lastDot !== false && substr_count($cleaned, '.') > 1) {
            $cleaned = str_replace('.', '', $cleaned);
        }

        if (! is_numeric($cleaned)) {
            return null;
        }

        return (int) round(((float) $cleaned) * 100);
    }

    /**
     * Tetri → a plain decimal string for form inputs ("25.50", "25").
     */
    public static function toInput(?int $tetri): string
    {
        if ($tetri === null) {
            return '';
        }

        return $tetri % 100 === 0 ? (string) intdiv($tetri, 100) : number_format($tetri / 100, 2, '.', '');
    }

    /**
     * Tetri for people to read, same format as the app's formatGel(): "1 250 ₾", "25,50 ₾" (ka), "25.50 ₾" (en).
     */
    public static function format(int $tetri, ?string $locale = null): string
    {
        $locale ??= app()->getLocale();
        $sign = $tetri < 0 ? '−' : '';
        $tetri = abs($tetri);
        $rest = $tetri % 100;

        return $sign.number_format(intdiv($tetri, 100), 0, '', "\u{202F}").($rest === 0 ? '' : ($locale === 'ka' ? ',' : '.').str_pad((string) $rest, 2, '0', STR_PAD_LEFT)).' ₾';
    }
}
