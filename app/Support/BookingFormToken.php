<?php

namespace App\Support;

use App\Models\Shop;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The hidden token a public booking form carries: it proves the form was loaded from this clinic's page a few seconds
 * to a couple of hours ago, and it works for one booking only (a retry of the same booking, with the same idempotency
 * key, still passes).
 */
class BookingFormToken
{
    /** A form sent sooner than this after it was shown was not filled in by a person. */
    public const MIN_SECONDS = 3;

    /** A token older than this is not accepted: a stolen or saved one cannot be used later. */
    public const MAX_SECONDS = 7200;

    public static function issue(Shop $shop): string
    {
        return Crypt::encryptString(now()->timestamp.'|'.$shop->id.'|'.Str::random(16));
    }

    /**
     * @throws ValidationException
     */
    public static function assertValid(Shop $shop, string $token, string $idempotencyKey): void
    {
        $reload = ValidationException::withMessages(['form_token' => __('This page is out of date. Reload it and try again.')]);

        try {
            $parts = explode('|', Crypt::decryptString($token));
        } catch (DecryptException) {
            throw $reload;
        }

        if (count($parts) !== 3 || ! ctype_digit($parts[0]) || (int) $parts[1] !== $shop->id) {
            throw $reload;
        }

        $age = now()->timestamp - (int) $parts[0];

        if ($age > self::MAX_SECONDS) {
            throw $reload;
        }

        if ($age < self::MIN_SECONDS) {
            throw ValidationException::withMessages(['form_token' => __('That was very quick. Please check your details and try again.')]);
        }

        $usedFor = Cache::get(self::usedKey($parts[2]));

        if ($usedFor !== null && $usedFor !== $idempotencyKey) {
            throw $reload;
        }
    }

    /** Called once a booking was made with the token. */
    public static function markUsed(string $token, string $idempotencyKey): void
    {
        try {
            $parts = explode('|', Crypt::decryptString($token));
        } catch (DecryptException) {
            return;
        }

        if (count($parts) === 3) {
            Cache::put(self::usedKey($parts[2]), $idempotencyKey, self::MAX_SECONDS + 60);
        }
    }

    private static function usedKey(string $nonce): string
    {
        return 'booking-form-token:'.$nonce;
    }
}
