<?php

namespace App\Support;

/**
 * Turns a phone number into what the SMS provider takes. Only Georgian mobile numbers get text messages: a landline or
 * a foreign number gives null, which means "no SMS".
 */
final class SmsNumber
{
    /**
     * Georgian mobile (+995 5XX XXX XXX) in international form without the plus (995555123456), or null.
     * This is the one place to change if the provider wants another format.
     */
    public static function forGeorgia(?string $phone): ?int
    {
        if ($phone === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($digits, '00995')) {
            $digits = substr($digits, 2);
        }

        if (strlen($digits) === 12 && str_starts_with($digits, '995')) {
            $digits = substr($digits, 3);
        } elseif (strlen($digits) !== 9) {
            return null;
        }

        return preg_match('/^5\d{8}$/', $digits) === 1 ? (int) ('995'.$digits) : null;
    }
}
