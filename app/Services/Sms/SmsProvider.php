<?php

namespace App\Services\Sms;

/**
 * A company that delivers text messages. The app only knows this interface, so UBill.ge can be swapped for another one.
 */
interface SmsProvider
{
    /**
     * Sends one message. Never throws and never sends twice: any problem comes back as a failed result.
     *
     * @param  string  $number  As SmsNumber::forGeorgia gives it
     */
    public function send(string $number, string $text): SmsResult;

    /**
     * Messages left on the account; null when unknown.
     */
    public function balance(): ?int;

    /**
     * The provider's raw delivery status of a sent message; null when unknown.
     */
    public function report(string $providerId): ?string;
}
