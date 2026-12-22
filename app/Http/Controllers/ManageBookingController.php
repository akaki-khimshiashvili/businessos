<?php

namespace App\Http\Controllers;

use App\Exceptions\BookingRefused;
use App\Models\Appointment;
use App\Models\Shop;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\PublicBooking;
use App\Services\Sms\ManageLink;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The page behind the link in a text message: one booking, and a button to cancel it (within the shop's notice time).
 * Nothing else of the shop or its other clients is shown.
 */
class ManageBookingController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private PublicBooking $booking) {}

    public function show(string $token): Response
    {
        [$shop, $appointment] = $this->resolve($token);

        return Inertia::render('Book/Manage', $this->currentShop->runAs($shop, fn (): array => $this->props($shop, $appointment, $token)));
    }

    public function cancel(string $token): RedirectResponse
    {
        [$shop, $appointment] = $this->resolve($token);

        try {
            $this->currentShop->runAs($shop, fn () => $this->booking->cancel($shop, $appointment));
        } catch (BookingRefused $refusal) {
            return back()->withErrors(['cancel' => $refusal->getMessage()]);
        }

        return back();
    }

    /**
     * @return array{0: Shop, 1: Appointment}
     */
    private function resolve(string $token): array
    {
        $appointment = ManageLink::find($token) ?? abort(404);
        $shop = Shop::query()->find($appointment->shop_id) ?? abort(404);

        return [$shop, $appointment];
    }

    /**
     * @return array<string, mixed>
     */
    private function props(Shop $shop, Appointment $appointment, string $token): array
    {
        $start = ClinicTime::local($shop, $appointment->starts_at);

        return [
            'clinic' => ['name' => $shop->name, 'phone' => $shop->phone, 'address' => $shop->address, 'city' => $shop->city, 'timezone' => $shop->timezone(), 'currency' => $shop->currency()->value, 'businessType' => $shop->business_type->value, 'appointmentKind' => null, 'slug' => (string) $shop->booking_slug, 'url' => '', 'hours' => []],
            'visit' => [
                'status' => $appointment->status->value,
                'serviceName' => $appointment->service_name,
                'date' => $start->toDateString(),
                'time' => $start->format('H:i'),
                'canCancel' => $this->booking->mayChange($shop, $appointment),
                'cancelNoticeHours' => BookingRules::for($shop)->cancelNoticeHours,
                'cancelBy' => $start->copy()->subHours(BookingRules::for($shop)->cancelNoticeHours)->format('d.m H:i'),
            ],
            'cancelUrl' => route('sms.manage.cancel', $token),
        ];
    }
}
