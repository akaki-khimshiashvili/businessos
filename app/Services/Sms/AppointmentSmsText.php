<?php

namespace App\Services\Sms;

use App\Models\Appointment;
use App\Models\Shop;
use App\Services\Booking\ClinicTime;
use Illuminate\Support\Str;

/**
 * The words of a booking text message, in the client's language (their own, else the shop's): short, one or two
 * segments, and nothing about what the visit is for.
 */
class AppointmentSmsText
{
    public const BUSINESS_NAME_LIMIT = 20;

    /**
     * The text with the code that proves a website booking's phone number: the code, the shop, the time and the manage link.
     */
    public function verification(Appointment $appointment, Shop $shop, string $code): string
    {
        $locale = $appointment->patient_locale ?: $shop->buyerLanguage();
        $at = ClinicTime::local($shop, $appointment->starts_at);

        return strtr(__(':business: your code is :code. Enter it to confirm your booking on :date :time. Valid :minutes min. :link', [], $locale), [
            ':business' => Str::limit(trim($shop->name), self::BUSINESS_NAME_LIMIT, ''),
            ':code' => $code,
            ':date' => $at->format('d.m'),
            ':time' => $at->format('H:i'),
            ':minutes' => (string) config('businessos.booking.verification_minutes'),
            ':link' => ManageLink::urlFor($appointment),
        ]);
    }

    /**
     * @param  string  $kind  confirmed | moved | cancelled
     */
    public function for(Appointment $appointment, Shop $shop, string $kind): string
    {
        $locale = $appointment->patient_locale ?: $shop->buyerLanguage();
        $at = ClinicTime::local($shop, $appointment->starts_at);
        $values = [
            ':business' => Str::limit(trim($shop->name), self::BUSINESS_NAME_LIMIT, ''),
            ':date' => $at->format('d.m'),
            ':time' => $at->format('H:i'),
        ];

        $text = strtr(__(match ($kind) {
            'moved' => ':business: your booking is moved to :date :time.',
            'cancelled' => ':business: your booking on :date :time is cancelled.',
            default => ':business: booking confirmed :date :time.',
        }, [], $locale), $values);

        if ($kind === 'cancelled') {
            $phone = trim((string) $shop->phone);

            return $phone !== '' ? $text.' '.strtr(__('To book again: :phone', [], $locale), [':phone' => $phone]) : $text;
        }

        return $text.' '.strtr(__('View or cancel your booking: :link', [], $locale), [':link' => ManageLink::urlFor($appointment)]);
    }
}
