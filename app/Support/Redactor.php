<?php

namespace App\Support;

/**
 * Takes anything that looks like a secret out of text before it is logged: bearer tokens, access tokens in URLs or
 * bodies, Meta (EAA...), Shopify (shpat_...) and Anthropic (sk-ant-...) keys.
 */
class Redactor
{
    private const PATTERNS = [
        '/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i' => 'Bearer [redacted]',
        '/\b((?:access_token|refresh_token|client_secret|api[_-]?key|x-api-key|x-shopify-access-token)["\']?\s*[=:]\s*["\']?)[^\s&"\',}]+/i' => '$1[redacted]',
        '/((?<!\w)key=)[^\s&"\',})]+/i' => '$1[redacted]',
        '/\bEAA[A-Za-z0-9]{8,}/' => '[redacted]',
        '/\bshp(?:at|ca|pa|ss)_[A-Za-z0-9]+/' => '[redacted]',
        '/\bsk-ant-[A-Za-z0-9_-]+/' => '[redacted]',
    ];

    public static function scrub(?string $text): string
    {
        if ($text === null) {
            return '';
        }

        return (string) preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text);
    }
}
