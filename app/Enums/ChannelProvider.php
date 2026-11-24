<?php

namespace App\Enums;

/**
 * A messaging account a shop can connect so its chats are imported automatically.
 */
enum ChannelProvider: string
{
    case Facebook = 'facebook';
    case Instagram = 'instagram';

    /**
     * The channel imported chats and orders are recorded under.
     */
    public function channel(): OrderChannel
    {
        return match ($this) {
            self::Facebook => OrderChannel::Facebook,
            self::Instagram => OrderChannel::Instagram,
        };
    }

    /**
     * The "object" Meta puts on webhooks for this provider.
     */
    public function webhookObject(): string
    {
        return match ($this) {
            self::Facebook => 'page',
            self::Instagram => 'instagram',
        };
    }

    public static function fromWebhookObject(string $object): ?self
    {
        return match ($object) {
            'page' => self::Facebook,
            'instagram' => self::Instagram,
            default => null,
        };
    }
}
