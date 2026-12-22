<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Cloudflare Turnstile, the captcha in front of what anonymous visitors can do (booking a visit, signing up). Off
 * (and invisible) until both keys are set and TURNSTILE_ENABLED is on, so local work and tests need nothing.
 * A token works once at Cloudflare: verify it once per request.
 */
class Turnstile
{
    public const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /** The form field (and JSON key) that carries the widget's token. */
    public const FIELD = 'cf_turnstile_response';

    public static function enabled(): bool
    {
        return (bool) config('services.turnstile.enabled')
            && filled(config('services.turnstile.site_key'))
            && filled(config('services.turnstile.secret'));
    }

    /** The public key for the widget; null while the captcha is off. */
    public static function siteKey(): ?string
    {
        return self::enabled() ? (string) config('services.turnstile.site_key') : null;
    }

    /**
     * Whether the token is a valid, unused one for this visitor. False for a missing or rejected token.
     *
     * @throws TurnstileUnavailable when Cloudflare cannot be reached or answers badly (so the visitor is told to retry)
     */
    public static function verify(?string $token, ?string $ip): bool
    {
        if (! self::enabled()) {
            return true;
        }

        if (! is_string($token) || $token === '' || strlen($token) > 2048) {
            return false;
        }

        try {
            $response = Http::asForm()->timeout(5)->post(self::VERIFY_URL, array_filter([
                'secret' => (string) config('services.turnstile.secret'),
                'response' => $token,
                'remoteip' => $ip,
            ]));
        } catch (ConnectionException $exception) {
            self::unavailable($exception->getMessage());
        }

        if ($response->serverError() || ! is_array($response->json())) {
            self::unavailable('HTTP '.$response->status());
        }

        if ($response->json('success') !== true) {
            return false;
        }

        $hosts = array_filter((array) config('services.turnstile.expected_hosts'));

        return $hosts === [] || in_array((string) $response->json('hostname'), $hosts, true);
    }

    /**
     * For a form that emails an address an anonymous visitor typed: checks the request's token (once) and answers with
     * a validation error on `captcha` when it is missing, rejected or Cloudflare cannot be reached. Does nothing while off.
     *
     * @throws ValidationException
     */
    public static function require(Request $request): void
    {
        if (! self::enabled()) {
            return;
        }

        try {
            if (self::verify($request->input(self::FIELD), $request->ip())) {
                return;
            }

            $message = __('Please confirm you are not a robot and try again.');
        } catch (TurnstileUnavailable) {
            $message = __('We could not run the security check right now. Please try again in a moment.');
        }

        throw ValidationException::withMessages(['captcha' => $message]);
    }

    /**
     * @throws TurnstileUnavailable
     */
    private static function unavailable(string $reason): never
    {
        try {
            Log::warning('Turnstile could not be reached: '.Redactor::scrub($reason));
        } catch (Throwable) {
            // Logging must never turn into a different failure.
        }

        throw new TurnstileUnavailable;
    }
}
