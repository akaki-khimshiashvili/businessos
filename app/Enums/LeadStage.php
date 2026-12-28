<?php

namespace App\Enums;

/**
 * How far a buyer of an online shop got on the way to an order.
 */
enum LeadStage: string
{
    case Asking = 'asking';
    case Choosing = 'choosing';
    case Ready = 'ready';
    case Details = 'details';
    case Ordered = 'ordered';

    /**
     * English label (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::Asking => 'Asking questions',
            self::Choosing => 'Choosing a product',
            self::Ready => 'Ready to order',
            self::Details => 'Gave contact details',
            self::Ordered => 'Ordered',
        };
    }
}
