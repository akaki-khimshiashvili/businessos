<?php

namespace App\Enums;

/**
 * Order lifecycle. Revenue counts only once an order is delivered.
 */
enum OrderStatus: string
{
    case New = 'new';
    case Confirmed = 'confirmed';
    case Packed = 'packed';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Returned = 'returned';
    case Cancelled = 'cancelled';

    /**
     * Orders still moving towards the buyer.
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::New, self::Confirmed, self::Packed, self::Sent];
    }
}
