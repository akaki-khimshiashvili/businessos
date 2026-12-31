<?php

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\OpsAlert;
use App\Models\SmsMessage;
use App\Models\SmsUsage;
use App\Notifications\AppointmentNotification;
use App\Services\Sms\AppointmentSms;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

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

it('stops codes, and so online bookings, once the business used its own messages of the month, and tells the owner once', function () {
    [$shop, $service] = publicClinic();
    SmsUsage::adjust($shop->id, SmsUsage::monthOf($shop, now()), $shop->plan()->smsPerMonth() - 1, 1);

    $this->postJson('/book/smile/appointments', bookingPayload($service))->assertCreated();

    foreach (['599 11 22 33', '599 11 22 44'] as $phone) {
        $this->postJson('/book/smile/appointments', bookingPayload($service, ['time' => '12:00', 'phone' => $phone]))->assertStatus(409)
            ->assertJsonPath('reason', 'code_unavailable')->assertJsonPath('message', fn (string $message) => str_contains($message, '+995322000000'));
    }

    Notification::assertSentTimes(AppointmentNotification::class, 1);

    // The next month starts from nothing.
    $this->travelTo(now()->addMonthNoOverflow()->startOfMonth()->addDays(2)->setTime(12, 0));
    expect(inShop($shop, fn () => app(AppointmentSms::class)->takeVerification('+995599112233')))->toBeNull();
});

it('counts codes toward the monthly limit of all shops and the shop’s own messages', function () {
    config(['services.sms.max_per_month' => 1]);
    [$shop, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service))->assertCreated();

    expect(app(AppointmentSms::class)->sentThisMonth())->toBe(1)
        ->and(app(AppointmentSms::class)->usedThisMonth($shop))->toBe(SmsMessage::withoutGlobalScopes()->sole()->segments);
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

it('stops one shop at its daily share of codes and leaves the other shops theirs', function () {
    config(['services.sms.max_verifications_per_shop_per_day' => 1]);
    [$shop, $service] = publicClinic();
    [, $other] = bookingClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service))->assertCreated();
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['time' => '12:00', 'phone' => '599 11 22 33']))->assertStatus(409)->assertJsonPath('reason', 'code_unavailable');

    expect(inShop($other, fn () => app(AppointmentSms::class)->takeVerification('+995599112233')))->toBeNull()
        ->and(OpsAlert::query()->where('key', "sms-verify-shop:{$shop->id}")->count())->toBe(1);
});

/** Puts a known code on the newest booking and enters it. */
function enterCode(TestResponse $booked): TestResponse
{
    $token = last(explode('/', $booked->json('manageUrl')));
    Appointment::withoutGlobalScopes()->latest('id')->first()->forceFill(['verification_code_hash' => Hash::make('123456')])->save();

    return test()->postJson("/book/smile/visit/{$token}/verify", ['code' => '123456']);
}

it('says nothing about a number’s other visits before its code is entered', function (array $rules, array $second, string $reason) {
    [$shop, $service] = publicClinic($rules);
    $colleague = clinicDoctor($shop, [$service]);
    enterCode($this->postJson('/book/smile/appointments', bookingPayload($service))->assertCreated())->assertOk();

    // A stranger typing the same number gets the same answer as for any other number.
    $booked = $this->postJson('/book/smile/appointments', bookingPayload($service, [...$second, ...(isset($second['time']) ? [] : ['doctor_id' => $colleague->id])]))->assertCreated();

    // Its owner, with the code, is told; the held time is free again and nothing is announced.
    enterCode($booked)->assertStatus(422)->assertJsonPath('reason', $reason)->assertJsonPath('verification', null);
    expect(Appointment::withoutGlobalScopes()->latest('id')->first()->status)->toBe(AppointmentStatus::Cancelled)
        ->and(Appointment::withoutGlobalScopes()->where('status', '!=', AppointmentStatus::Cancelled)->count())->toBe(1);
})->with([
    'too many visits' => [['max_upcoming_per_patient' => 1], ['time' => '12:00'], 'too_many'],
    'waiting for the clinic' => [['confirmation' => 'manual', 'max_upcoming_per_patient' => 5], ['time' => '12:00'], 'pending_exists'],
    'another visit at that time' => [['max_upcoming_per_patient' => 5], [], 'patient_busy'],
]);

it('does not let a stranger’s unverified bookings use up a patient’s limit', function () {
    [, $service] = publicClinic(['max_upcoming_per_patient' => 1]);
    $this->postJson('/book/smile/appointments', bookingPayload($service))->assertCreated();

    enterCode($this->postJson('/book/smile/appointments', bookingPayload($service, ['time' => '12:00']))->assertCreated())->assertOk();
});
