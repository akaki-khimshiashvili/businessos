<?php

namespace App\Enums;

/**
 * How interested a person who wrote in is in buying or booking (see LeadScoring). "None" is a person who is not a lead.
 */
enum LeadLevel: string
{
    case Hot = 'hot';
    case Warm = 'warm';
    case None = 'none';

    /**
     * Automatic signals only ever move a person to a higher rank.
     */
    public function rank(): int
    {
        return match ($this) {
            self::None => 0,
            self::Warm => 1,
            self::Hot => 2,
        };
    }
}
