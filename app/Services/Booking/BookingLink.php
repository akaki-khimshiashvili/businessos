<?php

namespace App\Services\Booking;

use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\ShopWebsite;

/**
 * The one address customers are sent to when they want to book by themselves: the business's own website when it is
 * online (the booking form opens on it), otherwise its booking page in this app.
 */
class BookingLink
{
    /** Opens the booking form as soon as the website loads (see clinic-site/booking-js). */
    public const FORM = '#book';

    /** Keeps a visitor on this app's page: the website's own way out when its booking form cannot load. */
    public const STAY = 'direct';

    /**
     * Null while the business takes no bookings online.
     */
    public static function for(Shop $shop): ?string
    {
        if (! $shop->booking_page_enabled || blank($shop->booking_slug)) {
            return null;
        }

        $website = self::website($shop);

        return $website !== null ? rtrim((string) $website->url, '/').'/'.self::FORM : route('book.show', $shop->booking_slug);
    }

    /**
     * Where this app's booking page sends its visitors: the website, once a version that opens the form by itself is
     * online. An older one would only show its front page.
     */
    public static function redirect(Shop $shop): ?string
    {
        $website = self::website($shop);

        return ($website?->settings['opens_booking'] ?? false) === true ? self::for($shop) : null;
    }

    private static function website(Shop $shop): ?ShopWebsite
    {
        $website = ShopWebsite::query()->withoutGlobalScope(ShopScope::class)->where('shop_id', $shop->id)->first();

        return $website !== null && $website->isPublic() && $website->template->isClinic() && filled($website->url) ? $website : null;
    }
}
