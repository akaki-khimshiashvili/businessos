<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Month names in the current locale.
 *
 * Georgian month names change form with context: Carbon's "F" alone gives "ნოემბერს" ("in November"),
 * while a heading needs the plain form "ნოემბერი". The plain form is what Carbon uses after a day number,
 * so we format with the day and drop it.
 */
class Dates
{
    public static function monthName(CarbonInterface $date): string
    {
        $withDay = $date->locale(app()->getLocale())->translatedFormat('j F');

        return preg_replace('/^\d+\s+/u', '', $withDay) ?? $withDay;
    }

    public static function monthYear(CarbonInterface $date): string
    {
        return self::monthName($date).' '.$date->year;
    }
}
