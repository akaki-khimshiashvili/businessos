<?php

namespace App\Services\Auth;

use App\Models\Shop;
use App\Support\Countries;
use App\Support\Tenancy\CurrentShop;

/**
 * Normalizes mobile numbers to E.164.
 *
 * Georgia: "555 12 34 56", "555123456", "995555123456", "+995 555-12-34-56" and "00995555123456" all become +9955XXXXXXXX.
 * Other countries: "+" or "00" followed by the full number is kept as typed; a national number gets the country's
 * calling code (after dropping one leading trunk "0").
 */
class PhoneNormalizer
{
    private const MIN_DIGITS = 8;

    private const MAX_DIGITS = 15;

    /**
     * @param  string|null  $country  ISO 3166-1 alpha-2 code; the current shop's country (else Georgia) when null.
     */
    public static function normalizeMobile(?string $input, ?string $country = null): ?string
    {
        if ($input === null) {
            return null;
        }

        $country = strtoupper($country ?? self::currentCountry());
        $trimmed = trim($input);
        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';
        $isInternational = str_starts_with($trimmed, '+') || str_starts_with($digits, '00');

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        if ($country === Countries::GEORGIA) {
            return self::normalizeGeorgian($digits, $isInternational);
        }

        if ($isInternational) {
            return self::internationalOrNull($digits);
        }

        $calling = Countries::callingCode($country);

        if ($calling === null) {
            return null;
        }

        if (str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return self::internationalOrNull($calling.$digits);
    }

    public static function looksLikeEmail(string $identifier): bool
    {
        return str_contains($identifier, '@');
    }

    /**
     * Formats +995555123456 as "+995 555 12 34 56" and other numbers as "+<calling code> <rest>" for display.
     */
    public static function format(?string $e164): ?string
    {
        if ($e164 === null) {
            return null;
        }

        if (preg_match('/^\+995(\d{3})(\d{2})(\d{2})(\d{2})$/', $e164, $m)) {
            return "+995 {$m[1]} {$m[2]} {$m[3]} {$m[4]}";
        }

        if (! preg_match('/^\+(\d+)$/', $e164, $m)) {
            return $e164;
        }

        $digits = $m[1];

        foreach ([3, 2, 1] as $length) {
            $prefix = substr($digits, 0, $length);

            if (strlen($digits) > $length && in_array($prefix, self::callingCodes(), true)) {
                return '+'.$prefix.' '.substr($digits, $length);
            }
        }

        return $e164;
    }

    private static function normalizeGeorgian(string $digits, bool $isInternational): ?string
    {
        if ($isInternational && ! str_starts_with($digits, '995')) {
            return self::internationalOrNull($digits);
        }

        if (strlen($digits) === 12 && str_starts_with($digits, '995')) {
            $digits = substr($digits, 3);
        }

        if (strlen($digits) === 9 && $digits[0] === '5') {
            return '+995'.$digits;
        }

        return null;
    }

    private static function internationalOrNull(string $digits): ?string
    {
        $length = strlen($digits);

        return $length >= self::MIN_DIGITS && $length <= self::MAX_DIGITS ? '+'.$digits : null;
    }

    private static function currentCountry(): string
    {
        $shop = app(CurrentShop::class)->get();

        return $shop instanceof Shop && $shop->country !== null ? $shop->country : Countries::GEORGIA;
    }

    /**
     * @return list<string>
     */
    private static function callingCodes(): array
    {
        static $codes = null;

        return $codes ??= array_values(array_unique(array_map(
            fn (string $code): string => (string) Countries::callingCode($code),
            Countries::codes(),
        )));
    }
}
