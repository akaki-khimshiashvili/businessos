<?php

namespace App\Services\Booking;

use App\Models\Shop;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The clinic's clock. Working hours and dates are wall-clock in the clinic's time zone; timestamps are stored in the
 * app's, so every moment built here is returned in the app's zone and ready to save or compare.
 */
class ClinicTime
{
    public static function at(Shop $shop, string $date, string $time = '00:00'): CarbonImmutable
    {
        return CarbonImmutable::parse($date.' '.$time, $shop->timezone())->setTimezone((string) config('app.timezone'));
    }

    public static function local(Shop $shop, CarbonInterface $moment): CarbonImmutable
    {
        return CarbonImmutable::instance($moment)->setTimezone($shop->timezone());
    }

    public static function date(Shop $shop, CarbonInterface $moment): string
    {
        return self::local($shop, $moment)->toDateString();
    }

    public static function today(Shop $shop): string
    {
        return self::date($shop, now());
    }

    public static function addDays(string $date, int $days): string
    {
        return CarbonImmutable::parse($date, 'UTC')->addDays($days)->toDateString();
    }

    /**
     * Every date from one to the other, both included.
     *
     * @return list<string>
     */
    public static function dates(string $from, string $to): array
    {
        $dates = [];

        for ($date = $from; $date <= $to; $date = self::addDays($date, 1)) {
            $dates[] = $date;
        }

        return $dates;
    }
}
