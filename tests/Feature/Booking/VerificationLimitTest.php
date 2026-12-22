<?php

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\OpsAlert;
use App\Services\Sms\AppointmentSms;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/*
| Booking codes cost the platform money and can be aimed at anyone's number: they are capped per number and per day across
| all shops, and over a cap the booking is refused rather than made without a code.
*/

beforeEach(function () {
    Bus::fake();
    Notification::fake();
    Mail::fake();
    config(['services.sms.enabled' => true, 'services.sms.driver' => 'log']);
});

/** Uses up codes for a number, as other shops' bookings would. */
function codesSentTo(string $phone, int $count): void
{
    foreach (range(1, $count) as $ignored) {
        expect(app(AppointmentSms::class)->takeVerification($phone))->toBeNull();
    }
}

it('refuses a booking once a number had five codes today, whichever shop sent them', function () {
    [, $service] = publicClinic();
    $phone = bookingPayload($service)['phone'];
    codesSentTo($phone, 5);

    $this->postJson('/book/smile/appointments', bookingPayload($service))->assertStatus(409)->assertJsonPath('reason', 'code_limit');
    expect(Appointment::withoutGlobalScopes()->count())->toBe(0);

    $this->travel(25)->hours();
    expect(app(AppointmentSms::class)->takeVerification($phone))->toBeNull();
});

it('refuses a resend over the cap and leaves the booking waiting with its first code', function () {
    [, $service] = publicClinic();
    $response = $this->postJson('/book/smile/appointments', bookingPayload($service))->assertCreated();
    $token = last(explode('/', $response->json('manageUrl')));
    codesSentTo(bookingPayload($service)['phone'], 4);
    $hash = Appointment::withoutGlobalScopes()->sole()->verification_code_hash;

    $this->travel(61)->seconds();
    $this->postJson("/book/smile/visit/{$token}/resend")->assertStatus(422)->assertJsonPath('reason', 'code_limit')->assertJsonPath('verification.resendsLeft', 2);

    expect(Appointment::withoutGlobalScopes()->sole()->verification_code_hash)->toBe($hash);
});

it('refuses bookings and alerts the operators when the platform used its codes for the day', function () {
    config(['services.sms.max_verifications_per_day' => 1]);
    [, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service))->assertCreated();
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['time' => '12:00', 'phone' => '599 11 22 33']))->assertStatus(409)->assertJsonPath('reason', 'code_unavailable');

    expect(Appointment::withoutGlobalScopes()->count())->toBe(1)
        ->and(OpsAlert::query()->where('key', 'sms-verification-cap')->count())->toBe(1);
});

it('counts codes toward the monthly limit of all shops, not the shop’s own allowance', function () {
    config(['services.sms.max_per_month' => 1]);
    [$shop, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service))->assertCreated();

    expect(app(AppointmentSms::class)->sentThisMonth())->toBe(1)
        ->and(app(AppointmentSms::class)->usedThisMonth($shop))->toBe(0);
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['time' => '12:00', 'phone' => '599 11 22 33']))->assertStatus(409)->assertJsonPath('reason', 'code_unavailable');
});

it('does not count a booking that was not made toward any limit', function () {
    [, $service] = publicClinic(['max_upcoming_per_patient' => 20]);

    foreach (range(1, 6) as $ignored) {
        $this->postJson('/book/smile/appointments', bookingPayload($service, ['time' => '03:00']))->assertStatus(409);
    }

    $this->postJson('/book/smile/appointments', bookingPayload($service))->assertCreated();
});

it('leaves a Georgian business to confirm a visit booked with a foreign number, one at a time', function () {
    [, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['phone' => '+44 7700 900123']))->assertCreated();

    $appointment = Appointment::withoutGlobalScopes()->sole();
    expect($appointment->status)->toBe(AppointmentStatus::Pending)->and($appointment->verification_code_hash)->toBeNull();

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['time' => '12:00', 'phone' => '+44 7700 900123']))->assertStatus(409)->assertJsonPath('reason', 'pending_exists');
});

it('books a foreign number at once for a business outside Georgia', function () {
    [$shop, $service] = publicClinic();
    $shop->update(['country' => 'DE']);

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['phone' => '+44 7700 900123']))->assertCreated();

    expect(Appointment::withoutGlobalScopes()->sole()->status)->toBe(AppointmentStatus::Confirmed);
});
