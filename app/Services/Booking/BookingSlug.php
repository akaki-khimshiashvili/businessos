<?php

namespace App\Services\Booking;

use App\Models\Shop;
use App\Services\Website\Transliterator;

/**
 * The address of a clinic's public booking page (/book/{slug}): suggested from its name, checked for shape and for
 * being free.
 */
class BookingSlug
{
    public const MIN = 3;

    public const MAX = 40;

    /** Words that would look like part of the app itself. */
    public const RESERVED = [
        'app', 'api', 'admin', 'www', 'book', 'booking', 'login', 'register', 'settings', 'static', 'assets', 'storage', 'help',
        'support', 'about', 'privacy', 'terms', 'dpa', 'null', 'undefined', 'clinic', 'clinics', 'visit', 'doctors', 'services',
        'availability', 'appointments', 'webhooks', 'up', 'status', 'invite', 'password', 'logout', 'home',
    ];

    /**
     * A free address for the clinic: its name in Latin letters, else "clinic-<id>".
     */
    public function suggest(Shop $shop): string
    {
        $base = $this->clean(Transliterator::latin($shop->name));
        $base = mb_substr($base, 0, self::MAX);

        if ($this->problem($base, $shop) === null) {
            return $base;
        }

        for ($number = 2; $number < 50; $number++) {
            $candidate = mb_substr($base, 0, self::MAX - strlen((string) $number) - 1).'-'.$number;

            if ($base !== '' && $this->problem($candidate, $shop) === null) {
                return $candidate;
            }
        }

        return 'clinic-'.$shop->id;
    }

    /**
     * Lower-case letters, digits and single hyphens.
     */
    public function clean(string $text): string
    {
        return trim((string) preg_replace('/-+/', '-', (string) preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($text))), '-');
    }

    /**
     * Why the address cannot be used (a message), or null when it can.
     */
    public function problem(string $slug, Shop $shop): ?string
    {
        if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug) !== 1) {
            return __('Use only small Latin letters, numbers and single hyphens.');
        }

        if (strlen($slug) < self::MIN || strlen($slug) > self::MAX) {
            return __('The address must be :min to :max characters.', ['min' => self::MIN, 'max' => self::MAX]);
        }

        if (in_array($slug, self::RESERVED, true)) {
            return __('This address is reserved. Choose another.');
        }

        if (Shop::query()->where('booking_slug', $slug)->whereKeyNot($shop->id)->exists()) {
            return __('This address is taken. Choose another.');
        }

        return null;
    }
}
