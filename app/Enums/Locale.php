<?php

namespace App\Enums;

enum Locale: string
{
    case Georgian = 'ka';
    case English = 'en';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
