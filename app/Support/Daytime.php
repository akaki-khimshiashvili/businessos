<?php

namespace App\Support;

use App\Models\Shop;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonInterface;

/**
 * The hours in which the app may write to buyers by itself (reminders, "it is back" messages): never at night.
 * Hours are on the shop's own clock (its time zone, the app's when there is no shop), from config businessos.followups.
 */
class Daytime
{
    public static function contains(?CarbonInterface $moment = null, ?Shop $shop = null): bool
    {
        $shop ??= app(CurrentShop::class)->get();
        $zone = $shop?->timezone() ?? config('app.timezone');
        $hour = ($moment ?? now())->copy()->setTimezone($zone)->hour;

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
