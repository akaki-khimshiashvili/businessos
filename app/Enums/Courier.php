<?php

namespace App\Enums;

enum Courier: string
{
    case Trackings = 'trackings';
    case Onway = 'onway';
    case Manual = 'manual';
    case Other = 'other';

    /**
     * English label (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::Trackings => 'Trackings.ge',
            self::Onway => 'Onway.ge',
            self::Manual => 'Own delivery',
            self::Other => 'Other courier',
        };
    }
}
