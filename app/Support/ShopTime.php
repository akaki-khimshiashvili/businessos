<?php

namespace App\Support;

use App\Models\Shop;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonInterface;

/**
 * Clock times shown to a shop's owner and team are on the shop's own clock. Timestamps are stored in the app's time
 * zone; this only changes how they are read out.
 */
class ShopTime
{
    /**
     * The moment on the shop's clock (the current shop's when none is given, the app's time zone without a shop).
     */
    public static function local(CarbonInterface $moment, ?Shop $shop = null): CarbonInterface
    {
        $shop ??= app(CurrentShop::class)->get();

        return $moment->copy()->setTimezone($shop?->timezone() ?? config('app.timezone'));
    }

    /**
     * Now on the shop's clock.
     */
    public static function now(?Shop $shop = null): CarbonInterface
    {
        return self::local(now(), $shop);
    }
}
