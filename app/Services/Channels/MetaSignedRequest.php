<?php

namespace App\Services\Channels;

/**
 * Reads the "signed_request" Meta posts to the deauthorize and data deletion callbacks: a base64url signature and a
 * base64url JSON payload joined by a dot, signed with HMAC-SHA256 using the app secret.
 */
class MetaSignedRequest
{
    /**
     * The payload (with "user_id", the person's app-scoped id) when the signature is valid; null otherwise.
     *
     * @return array<string, mixed>|null
     */
    public static function parse(?string $signedRequest, ?string $secret): ?array
    {
        if ($signedRequest === null || $secret === null || $secret === '' || substr_count($signedRequest, '.') !== 1) {
            return null;
        }

        [$encodedSignature, $encodedPayload] = explode('.', $signedRequest, 2);
        $signature = self::decode($encodedSignature);
        $payload = json_decode((string) self::decode($encodedPayload), true);

        if ($signature === null || ! is_array($payload) || strtoupper((string) ($payload['algorithm'] ?? '')) !== 'HMAC-SHA256') {
            return null;
        }

        if (! hash_equals(hash_hmac('sha256', $encodedPayload, $secret, true), $signature)) {
            return null;
        }

        return isset($payload['user_id']) && $payload['user_id'] !== '' ? $payload : null;
    }

    /**
     * Builds a signed request the way Meta does (for tests and local checks).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function make(array $payload, string $secret): string
    {
        $encodedPayload = self::encode((string) json_encode(['algorithm' => 'HMAC-SHA256', 'issued_at' => time(), ...$payload]));

        return self::encode(hash_hmac('sha256', $encodedPayload, $secret, true)).'.'.$encodedPayload;
    }

    private static function decode(string $value): ?string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
