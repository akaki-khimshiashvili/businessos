<?php

namespace App\Services\Website;

use App\Models\Shop;
use App\Support\Terms;

/**
 * The words a booking website says. A clinic's site keeps its wording exactly; an appointments business's site swaps the
 * clinic words (see Terms) and a few lines that make no sense outside a clinic ("Our doctors", "Please call the clinic").
 */
final class SiteWords
{
    /** @var array<string, string> English line of the clinic site => its line for an appointments business. */
    private const EVERYDAY = [
        'Our doctors' => 'Our team',
        'Doctors' => 'Team',
        'No free times soon. Please call the clinic.' => 'No free times soon. Please call us.',
        'Could not reach the clinic. Check your connection and try again.' => 'Could not reach us. Check your connection and try again.',
        'Note for the clinic (optional)' => 'Note for us (optional)',
        'The clinic will confirm your visit shortly.' => 'We will confirm your booking shortly.',
        'Book appointment' => 'Book now',
        'Book your visit' => 'Book your appointment',
        'Manage your visit' => 'Manage your booking',
        'Your visit is booked' => 'Your booking is confirmed',
        'Times are in clinic time (:zone)' => 'Times are in local time (:zone)',
    ];

    private function __construct(private readonly Terms $terms) {}

    public static function forShop(?Shop $shop): self
    {
        return new self(Terms::forShop($shop));
    }

    public function isEveryday(): bool
    {
        return $this->terms->isActive();
    }

    /**
     * The line in the site's language (the caller sets the locale), in everyday words for an appointments business.
     *
     * @param  array<string, string|int|float>  $replace
     */
    public function t(string $key, array $replace = []): string
    {
        return $this->terms->t($this->terms->isActive() ? (self::EVERYDAY[$key] ?? $key) : $key, $replace);
    }
}
