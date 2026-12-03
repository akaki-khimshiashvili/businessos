<?php

namespace App\Enums;

/**
 * A messaging account a shop can connect so its chats are imported automatically.
 */
enum ChannelProvider: string
{
    case Facebook = 'facebook';
    case Instagram = 'instagram';
    case Whatsapp = 'whatsapp';

    /**
     * The channel imported chats and orders are recorded under.
     */
    public function channel(): OrderChannel
    {
        return match ($this) {
            self::Facebook => OrderChannel::Facebook,
            self::Instagram => OrderChannel::Instagram,
            self::Whatsapp => OrderChannel::Whatsapp,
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
            self::Whatsapp => 'whatsapp_business_account',
        };
    }

    /**
     * Only chats: WhatsApp has no posts, comments or list of past conversations to read.
     */
    public function isMessagingOnly(): bool
    {
        return $this === self::Whatsapp;
    }

    public static function fromWebhookObject(string $object): ?self
    {
        return match ($object) {
            'page' => self::Facebook,
            'instagram' => self::Instagram,
            'whatsapp_business_account' => self::Whatsapp,
            default => null,
        };
    }
}
