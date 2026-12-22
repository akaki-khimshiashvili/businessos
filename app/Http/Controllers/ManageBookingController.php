<?php

namespace App\Http\Controllers;

use App\Exceptions\BookingRefused;
use App\Exceptions\VerificationRefused;
use App\Models\Appointment;
use App\Models\Shop;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\PhoneVerification;
use App\Services\Booking\PublicBooking;
use App\Services\Sms\ManageLink;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The page behind the link in a text message: one booking, and a button to cancel it (within the shop's notice time).
 * Nothing else of the shop or its other clients is shown.
 */
class ManageBookingController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private PublicBooking $booking, private PhoneVerification $verification) {}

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
     * The code texted to the patient: the right one makes the booking real.
     */
    public function verify(Request $request, string $token): JsonResponse
    {
        [$shop, $appointment] = $this->resolve($token);
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\s*\d{6}\s*$/']], ['code.regex' => __('Enter the 6-digit code.')]);

        return $this->currentShop->runAs($shop, function () use ($shop, $appointment, $data): JsonResponse {
            try {
                $appointment = $this->verification->verify($appointment, $data['code']);
            } catch (VerificationRefused $refusal) {
                return $this->refused($appointment, $refusal);
            }

            return response()->json(['visit' => $this->visit($shop, $appointment)]);
        });
    }

    /**
     * A new code for a booking still waiting for one.
     */
    public function resend(string $token): JsonResponse
    {
        [$shop, $appointment] = $this->resolve($token);

        return $this->currentShop->runAs($shop, function () use ($shop, $appointment): JsonResponse {
            try {
                $appointment = $this->verification->resend($appointment);
            } catch (VerificationRefused $refusal) {
                return $this->refused($appointment, $refusal);
            }

            return response()->json(['visit' => $this->visit($shop, $appointment)]);
        });
    }

    private function refused(Appointment $appointment, VerificationRefused $refusal): JsonResponse
    {
        return response()->json([
            'message' => $refusal->getMessage(),
            'reason' => $refusal->reason,
            'secondsLeft' => $refusal->secondsLeft,
            'verification' => $this->verification->state($appointment->refresh()),
        ], 422);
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
        return [
            'clinic' => ['name' => $shop->name, 'phone' => $shop->phone, 'address' => $shop->address, 'city' => $shop->city, 'timezone' => $shop->timezone(), 'currency' => $shop->currency()->value, 'businessType' => $shop->business_type->value, 'appointmentKind' => null, 'slug' => (string) $shop->booking_slug, 'url' => '', 'hours' => []],
            'visit' => $this->visit($shop, $appointment),
            'cancelUrl' => route('sms.manage.cancel', $token),
            'verifyUrl' => route('sms.manage.verify', $token),
            'resendUrl' => route('sms.manage.resend', $token),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function visit(Shop $shop, Appointment $appointment): array
    {
        $start = ClinicTime::local($shop, $appointment->starts_at);

        return [
            'status' => $appointment->status->value,
            'serviceName' => $appointment->service_name,
            'date' => $start->toDateString(),
            'time' => $start->format('H:i'),
            'canCancel' => $this->booking->mayChange($shop, $appointment),
            'cancelNoticeHours' => BookingRules::for($shop)->cancelNoticeHours,
            'cancelBy' => $start->copy()->subHours(BookingRules::for($shop)->cancelNoticeHours)->format('d.m H:i'),
            'verification' => $this->verification->state($appointment),
        ];
    }
}
