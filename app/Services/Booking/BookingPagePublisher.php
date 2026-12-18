<?php

namespace App\Services\Booking;

use App\Models\Doctor;
use App\Models\Service;
use App\Models\Shop;
use App\Models\User;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Validation\ValidationException;

/**
 * Puts a clinic's public booking page online: the one click behind "Create my booking page" and behind the clinic's
 * website (which books through that page).
 */
class BookingPagePublisher
{
    public function __construct(private CurrentShop $currentShop, private BookingSlug $slugs, private ScheduleReview $review) {}

    /**
     * Opens patient bookings, picks an address from the clinic's name, shows every active doctor, and gives a doctor who
     * offers nothing yet all of the clinic's services.
     */
    public function publish(Shop $shop, ?User $actor = null): void
    {
        $this->currentShop->runAs($shop, function () use ($shop, $actor): void {
            $this->savePage($shop, ['booking_slug' => $shop->booking_slug, 'booking_page_enabled' => true]);
            BookingRules::save($shop, ['enabled' => true]);

            $serviceIds = Service::query()->where('is_active', true)->pluck('id');

            Doctor::query()->where('is_active', true)->with('services')->get()->each(function (Doctor $doctor) use ($serviceIds): void {
                $doctor->update(['accepts_bookings' => true, 'show_on_booking_page' => true]);

                if ($doctor->services->isEmpty()) {
                    $doctor->services()->syncWithoutDetaching($serviceIds);
                }
            });

            $this->review->run($actor);
        });
    }

    /**
     * The booking page's address and switch. Turning it on without an address picks one from the clinic's name.
     *
     * @param  array<string, mixed>  $page
     *
     * @throws ValidationException
     */
    public function savePage(Shop $shop, array $page): void
    {
        $slug = array_key_exists('booking_slug', $page) ? $this->slugs->clean((string) $page['booking_slug']) : $shop->booking_slug;
        $enabled = (bool) ($page['booking_page_enabled'] ?? $shop->booking_page_enabled);

        if ($enabled && ($slug === null || $slug === '')) {
            $slug = $this->slugs->suggest($shop);
        }

        if ($slug !== null && $slug !== '' && $slug !== $shop->booking_slug && ($problem = $this->slugs->problem($slug, $shop)) !== null) {
            throw ValidationException::withMessages(['booking_slug' => $problem]);
        }

        $shop->update(['booking_slug' => $slug === '' ? null : $slug, 'booking_page_enabled' => $enabled]);
    }
}
