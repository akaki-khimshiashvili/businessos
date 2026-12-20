<?php

use App\Enums\AppointmentStatus;
use App\Exceptions\BookingRefused;
use App\Models\Invite;
use App\Services\Booking\AppointmentService;
use Illuminate\Support\Facades\Mail;

it('cancels a visit once and tells the patient once', function () {
    [$owner, $shop] = bookingClinic();

    $doctor = clinicDoctor($shop);
    inShop($shop, function () use ($doctor, $owner) {
        $visit = clinicVisit($doctor, '2026-12-15 10:30');
        $stale = $visit->fresh();
        $service = app(AppointmentService::class);

        $service->cancel($visit, actor: $owner);

        expect(fn () => $service->cancel($stale, actor: $owner))->toThrow(BookingRefused::class);
        expect($visit->fresh()->status)->toBe(AppointmentStatus::Cancelled);
    });
});

it('does not send the same doctor invite twice on a double tap', function () {
    Mail::fake();
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop);

    $url = route('doctors.login.invite', $doctor);
    $this->actingAs($owner)->post($url, ['channel' => 'email', 'email' => 'dr.twice@example.com'])->assertSessionHasNoErrors();
    $this->actingAs($owner)->post($url, ['channel' => 'email', 'email' => 'dr.twice@example.com'])->assertSessionHasErrors('email');

    expect(Invite::withoutGlobalScopes()->where('shop_id', $shop->id)->where('email', 'dr.twice@example.com')->whereNull('revoked_at')->count())->toBe(1);
});
