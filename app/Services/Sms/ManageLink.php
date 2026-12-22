<?php

namespace App\Services\Sms;

use App\Models\Appointment;

/**
 * The short link in a text message (/c/{token}) where the client can see and cancel their booking. The token is the
 * visit's id with a 40-bit signature of it, so nothing is stored and it cannot be guessed; the page is rate limited.
 */
class ManageLink
{
    /** The link stops working this many days after the visit ended. */
    public const DAYS_AFTER = 1;

    private const SIGNATURE_LENGTH = 10;

    public static function tokenFor(Appointment $appointment): string
    {
        return self::signature($appointment->shop_id, $appointment->id).base_convert((string) $appointment->id, 10, 36);
    }

    public static function urlFor(Appointment $appointment): string
    {
        return route('sms.manage', self::tokenFor($appointment));
    }

    /**
     * The visit a link belongs to (in any shop), or null: malformed, wrong signature, unknown or long past.
     */
    public static function find(string $token): ?Appointment
    {
        if (preg_match('/^[a-f0-9]{'.self::SIGNATURE_LENGTH.'}[a-z0-9]{1,10}$/', $token) !== 1) {
            return null;
        }

        $id = (int) base_convert(substr($token, self::SIGNATURE_LENGTH), 36, 10);
        $appointment = $id > 0 ? Appointment::withoutGlobalScopes()->find($id) : null;

        if ($appointment === null || ! hash_equals(self::signature($appointment->shop_id, $appointment->id), substr($token, 0, self::SIGNATURE_LENGTH))) {
            return null;
        }

        return $appointment->ends_at->copy()->addDays(self::DAYS_AFTER)->isPast() ? null : $appointment;
    }

    private static function signature(int $shopId, int $appointmentId): string
    {
        return substr(hash_hmac('sha256', "manage|{$shopId}|{$appointmentId}", (string) config('app.key')), 0, self::SIGNATURE_LENGTH);
    }
}
