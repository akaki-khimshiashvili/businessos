<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * The hours in which the app may write to buyers by itself (reminders, "it is back" messages): never at night.
 * Hours are in the app's timezone (Tbilisi), from config businessos.followups.
 */
class Daytime
{
    public static function contains(?CarbonInterface $moment = null): bool
    {
        $hour = ($moment ?? now())->copy()->setTimezone(config('app.timezone'))->hour;

        return $hour >= self::startsAt() && $hour < self::endsAt();
    }

    public static function startsAt(): int
    {
        return (int) config('businessos.followups.day_starts');
    }

    public static function endsAt(): int
    {
        return (int) config('businessos.followups.day_ends');
    }
}
