<?php

namespace App\Services\Auth;

/**
 * Normalizes Georgian mobile numbers to E.164: +9955XXXXXXXX.
 *
 * Accepts "555 12 34 56", "555123456", "995555123456", "+995 555-12-34-56", "00995555123456".
 */
class PhoneNormalizer
{
    public static function normalizeMobile(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $input) ?? '';

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        if (strlen($digits) === 12 && str_starts_with($digits, '995')) {
            $digits = substr($digits, 3);
        }

        if (strlen($digits) === 9 && $digits[0] === '5') {
            return '+995'.$digits;
        }

        return null;
    }

    public static function looksLikeEmail(string $identifier): bool
    {
        return str_contains($identifier, '@');
    }

    /**
     * Formats +995555123456 as "+995 555 12 34 56" for display.
     */
    public static function format(?string $e164): ?string
    {
        if ($e164 === null || ! preg_match('/^\+995(\d{3})(\d{2})(\d{2})(\d{2})$/', $e164, $m)) {
            return $e164;
        }

        return "+995 {$m[1]} {$m[2]} {$m[3]} {$m[4]}";
    }
}
