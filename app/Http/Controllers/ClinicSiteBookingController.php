<?php

namespace App\Http\Controllers;

use App\Enums\BusinessType;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Services\Booking\ClinicTime;
use App\Support\BookingFormToken;
use App\Support\BookingRules;
use App\Support\Turnstile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Booking for a clinic's own website (on another domain): the same availability, next-free and booking as the
 * /book/{slug} page, found by the website's address instead and without a session (see StorefrontCors for the headers).
 * Patients and clients manage their visit on this app, through the link in the booking's response.
 */
class ClinicSiteBookingController extends PublicBookingController
{
    /**
     * What the site's booking form needs to start: the clinic, its services and doctors, the rules, and the form token.
     */
    public function config(string $subdomain): JsonResponse
    {
        return $this->inSite($subdomain, function (Shop $shop) use ($subdomain): JsonResponse {
            $rules = BookingRules::for($shop);

            return response()->json([
                'clinic' => $this->clinic($shop),
                ...$this->booking->catalog($shop),
                'rules' => ['daysAhead' => $rules->daysAhead, 'confirmation' => $rules->confirmation, 'cancelNoticeHours' => $rules->cancelNoticeHours],
                'today' => ClinicTime::today($shop),
                'formToken' => BookingFormToken::issue($shop),
                'turnstileSiteKey' => Turnstile::siteKey(),
                'links' => [
                    'availability' => route('storefront.booking.availability', $subdomain),
                    'nextFree' => route('storefront.booking.next-free', $subdomain),
                    'store' => route('storefront.booking.store', $subdomain),
                    'manage' => route('book.show', $shop->booking_slug),
                    'terms' => route('legal.terms'),
                    'privacy' => route('legal.privacy'),
                ],
            ], 200, [], JSON_UNESCAPED_UNICODE);
        });
    }

    public function siteAvailability(Request $request, string $subdomain): JsonResponse
    {
        return $this->inSite($subdomain, fn (Shop $shop): JsonResponse => $this->availability($request, $shop->booking_slug));
    }

    public function siteNextFree(Request $request, string $subdomain): JsonResponse
    {
        return $this->inSite($subdomain, fn (Shop $shop): JsonResponse => $this->nextFree($request, $shop->booking_slug));
    }

    public function siteStore(Request $request, string $subdomain): JsonResponse
    {
        return $this->inSite($subdomain, fn (Shop $shop): JsonResponse => $this->store($request, $shop->booking_slug));
    }

    /**
     * Finds the clinic behind a live clinic website; 404 for an unknown or non-clinic site, 410 once offline, and the
     * "booking is closed" answer while the clinic takes no bookings online.
     */
    private function inSite(string $subdomain, callable $callback): JsonResponse
    {
        $website = ShopWebsite::findPublic($subdomain);

        if ($website === null || ! $website->template->isClinic()) {
            return response()->json(['closed' => true], 404);
        }

        if (! $website->isPublic()) {
            return response()->json(['closed' => true], 410);
        }

        $shop = Shop::query()->whereKey($website->shop_id)->whereIn('business_type', [BusinessType::Clinic, BusinessType::Appointments])->first();

        if ($shop === null) {
            return response()->json(['closed' => true], 404);
        }

        $subdomain = $website->subdomain;

        return $this->currentShop->runAs($shop, function () use ($shop, $callback): JsonResponse {
            if (! $shop->booking_page_enabled || $shop->booking_slug === null
                || ! BookingRules::for($shop)->enabled) {
                $closed = $this->closed($shop);

                return $closed->setData([...(array) $closed->getData(true), 'closed' => true]);
            }

            return $callback($shop);
        });
    }
}
