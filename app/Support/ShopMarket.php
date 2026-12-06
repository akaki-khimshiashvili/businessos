<?php

namespace App\Support;

use App\Models\Shop;

/**
 * What an AI prompt must know about the market a shop sells in: the country, the currency, the phone format and
 * whether the Georgian-market specifics (holidays, couriers, Tbilisi) apply.
 */
class ShopMarket
{
    /**
     * "Georgia", "United States".
     */
    public static function country(Shop $shop): string
    {
        return Countries::englishName($shop->country ?? Countries::GEORGIA);
    }

    /**
     * "Georgian lari (₾, GEL)", "US dollar ($, USD)".
     */
    public static function currency(Shop $shop): string
    {
        $currency = $shop->currency();

        return "{$currency->label()} ({$currency->symbol()}, {$currency->value})";
    }

    /**
     * How the shop's prices look in a reply: "119 ₾" or "$119".
     */
    public static function priceExample(Shop $shop, int $minor = 11900): string
    {
        return Money::format($minor, 'en', $shop->currency());
    }

    /**
     * How buyers' phone numbers are written and kept.
     */
    public static function phoneGuidance(Shop $shop): string
    {
        if ($shop->isGeorgian()) {
            return 'Phone numbers are Georgian mobiles: +995 5XX XX XX XX (or just the nine digits starting with 5).';
        }

        $code = Countries::callingCode($shop->country ?? Countries::GEORGIA);

        return 'Phone numbers are written in international format with the country code'.($code !== null ? " (+{$code} for ".self::country($shop).')' : '').'.';
    }

    /**
     * One sentence for the top of a prompt: where the shop sells and in what money.
     */
    public static function sentence(Shop $shop): string
    {
        return 'The shop sells in '.self::country($shop).' and its prices are in '.self::currency($shop).'.';
    }
}
