<?php

namespace App\Enums;

/**
 * Where the buyer wrote to the shop.
 */
enum OrderChannel: string
{
    case Instagram = 'instagram';
    case Facebook = 'facebook';
    case Whatsapp = 'whatsapp';
    case Viber = 'viber';
    case Phone = 'phone';
    case Shopify = 'shopify';
    case Other = 'other';

    /**
     * English label (translation key), same as the app shows.
     */
    public function label(): string
    {
        return match ($this) {
            self::Instagram => 'Instagram',
            self::Facebook => 'Facebook',
            self::Whatsapp => 'WhatsApp',
            self::Viber => 'Viber',
            self::Phone => 'Phone call',
            self::Shopify => 'Shopify',
            self::Other => 'Other',
        };
    }
}
