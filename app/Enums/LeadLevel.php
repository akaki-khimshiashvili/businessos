<?php

namespace App\Enums;

/**
 * How interested a person who wrote in is in buying or booking (see LeadScoring). "Cold" is only for online shops (see ShopLeads): wrote in, with little sign of buying. "None" is a person who is not a lead.
 */
enum LeadLevel: string
{
    case Hot = 'hot';
    case Warm = 'warm';
    case Cold = 'cold';
    case None = 'none';

    /**
     * Automatic signals only ever move a person to a higher rank.
     */
    public function rank(): int
    {
        return match ($this) {
            self::None => 0,
            self::Cold => 1,
            self::Warm => 2,
            self::Hot => 3,
        };
    }
}
