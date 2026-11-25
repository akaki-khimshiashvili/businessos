<?php

namespace App\Services\Channels;

/**
 * Meta writes the same Instagram message id in more than one way: the send call answers with
 * "ig_dm_item:1:IGMessageID:…:<number>" and the webhook echo says "new_ig_dm_item:1:IGMessageID:…:<number>"
 * (both base64, with "Z" written as "ZA" and "=" as "ZD"). Comparing the message number tells they are the same message.
 * Other ids (Messenger's "m_…", demo ids) are compared as they are.
 */
final class MetaMessageId
{
    public static function same(?string $first, ?string $second): bool
    {
        return $first !== null && $second !== null && self::key($first) === self::key($second);
    }

    public static function key(string $mid): string
    {
        $base64 = preg_replace_callback('/Z[AD]/', fn (array $match): string => $match[0] === 'ZA' ? 'Z' : '=', $mid) ?? $mid;
        $decoded = base64_decode(strtr($base64, '-_', '+/'), true);

        if (is_string($decoded) && preg_match('/^(?:new_)?ig_dm_item:\d+:IGMessageID:[\d:]*:(\d+)$/', $decoded, $match) === 1) {
            return 'ig:'.$match[1];
        }

        return $mid;
    }
}
