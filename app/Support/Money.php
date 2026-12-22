<?php

namespace App\Support;

use App\Enums\Currency;
use App\Support\Tenancy\CurrentShop;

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
     * Minor units for people to read, same format as the app's formatMoney(): "1 250 ₾", "25,50 ₾" (ka), "25.50 ₾" (en),
     * "$1,250.50" (en), "$1 250,50" (ka). The currency defaults to the current shop's, else lari.
     */
    public static function format(int $minor, ?string $locale = null, ?Currency $currency = null): string
    {
        $locale ??= app()->getLocale();
        $currency ??= self::currency();
        $sign = $minor < 0 ? '−' : '';
        $minor = abs($minor);
        $rest = $minor % 100;
        $separator = $currency !== Currency::Gel && $locale === 'en' ? ',' : "\u{202F}";
        $number = number_format(intdiv($minor, 100), 0, '', $separator).($rest === 0 ? '' : ($locale === 'ka' ? ',' : '.').str_pad((string) $rest, 2, '0', STR_PAD_LEFT));

        return $currency->symbolFirst() ? $sign.$currency->symbol().$number : $sign.$number.' '.$currency->symbol();
    }

    /**
     * A service price for people to read: "Free" for zero, else the amount (see format()).
     */
    public static function price(int $minor, ?string $locale = null, ?Currency $currency = null): string
    {
        return $minor === 0 ? __('Free') : self::format($minor, $locale, $currency);
    }

    /**
     * The current shop's currency (lari outside a shop).
     */
    public static function currency(): Currency
    {
        return app(CurrentShop::class)->get()?->currency() ?? Currency::Gel;
    }
}
