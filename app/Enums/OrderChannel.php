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
    case Other = 'other';
}
