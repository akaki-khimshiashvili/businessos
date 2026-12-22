<?php

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\BookingAudience;
use App\Enums\ShopRole;
use App\Exceptions\BookingRefused;
use App\Mail\PatientAppointmentMail;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Service;
use App\Models\Shop;
use App\Models\SmsMessage;
use App\Notifications\AppointmentNotification;
use App\Services\Booking\AppointmentService;
use App\Services\Booking\ClinicTime;
use App\Services\Sms\AppointmentSmsText;
use App\Services\Sms\ManageLink;
use App\Services\Sms\Segments;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * A website booking made with the platform's SMS on: it waits for the code texted to the patient.
 *
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $change
 * @return array{0: Shop, 1: Service, 2: Doctor, 3: Appointment, 4: string, 5: string}
 */
function awaitingBooking(array $rules = [], array $change = []): array
{
    Bus::fake();
    Notification::fake();
    Mail::fake();
    config(['services.sms.enabled' => true, 'services.sms.driver' => 'log']);
    [$shop, $service, $doctor] = publicClinic($rules);
    $response = test()->postJson('/book/smile/appointments', bookingPayload($service, ['date' => '2026-12-17', 'time' => '12:00', 'email' => 'nino@example.com', ...$change]))->assertCreated();
    $visit = inShop($shop, fn (): Appointment => Appointment::withoutGlobalScopes()->latest('id')->firstOrFail());

    return [$shop, $service, $doctor, $visit, last(explode('/', $response->json('manageUrl'))), lastVerificationCode($shop)];
}

function verificationTexts(Shop $shop): Collection
{
    return SmsMessage::withoutGlobalScopes()->where('shop_id', $shop->id)->orderBy('id')->get();
}

function lastVerificationCode(Shop $shop): string
{
    $text = (string) verificationTexts($shop)->where('kind', 'verification')->last()?->text;
    preg_match('/\b(\d{6})\b/', (string) preg_replace('#https?://\S+#', '', $text), $found);

    return $found[1] ?? '';
}

function freshVisit(Shop $shop, Appointment $visit): Appointment
{
    return inShop($shop, fn (): Appointment => Appointment::withoutGlobalScopes()->findOrFail($visit->id));
}

it('books a website visit as awaiting verification and texts one short message with the code and the manage link', function () {
    [$shop, , , $visit, $token, $code] = awaitingBooking();

    expect($visit->status)->toBe(AppointmentStatus::Pending)
        ->and($visit->isAwaitingVerification())->toBeTrue()
        ->and($visit->verification_expires_at->equalTo(now()->addMinutes(5)))->toBeTrue()
        ->and($visit->verification_code_hash)->not->toBe($code)
        ->and(Hash::check($code, $visit->verification_code_hash))->toBeTrue()
        ->and($code)->toMatch('/^\d{6}$/');

    $texts = verificationTexts($shop);
    expect($texts)->toHaveCount(1)->and($texts[0]->kind)->toBe('verification')->and($texts[0]->text)->toStartWith("Smile Clinic: code {$code} ")->toContain('/c/')->and($texts[0]->segments)->toBe(1);

    Notification::assertNothingSent();
    Mail::assertNothingQueued();

    $this->get("/book/smile/visit/{$token}")->assertInertia(fn ($page) => $page->where('visit.verification.attemptsLeft', 5)->where('visit.verification.resendsLeft', 2)->where('visit.status', 'pending'));
});

it('keeps the Georgian code text to one message, shortening a long business name', function () {
    [$shop, , , $visit] = awaitingBooking();

    $text = inShop($shop, function () use ($shop, $visit): string {
        $shop->forceFill(['name' => 'სტომატოლოგიური კლინიკა']);

        return app(AppointmentSmsText::class)->verification(freshVisit($shop, $visit)->forceFill(['patient_locale' => 'ka']), $shop, '123456');
    });

    expect($text)->toContain('კოდი 123456')->toEndWith(ManageLink::urlFor($visit))->and(Segments::count($text))->toBe(1);
});

it('sends the code even when the owner has the shop’s own texts switched off', function () {
    [$shop] = awaitingBooking(['sms_enabled' => false]);

    expect(verificationTexts($shop)->pluck('kind')->all())->toBe(['verification']);
});

it('books at once when the platform cannot send texts at all', function () {
    Notification::fake();
    config(['services.sms.enabled' => false]);
    [$shop, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service))->assertCreated()->assertJsonPath('awaitingVerification', false);

    $visit = inShop($shop, fn () => Appointment::withoutGlobalScopes()->firstOrFail());
    expect($visit->status)->toBe(AppointmentStatus::Confirmed)->and($visit->verification_expires_at)->toBeNull();
    Notification::assertSentTimes(AppointmentNotification::class, 1);
});

it('holds the time while the code is awaited, for everyone', function () {
    [$shop, $service, , $visit] = awaitingBooking();

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['date' => '2026-12-17', 'time' => '12:00', 'phone' => '599 11 22 33', 'name' => 'Other Person']))
        ->assertStatus(409)->assertJsonPath('refresh', true);

    $free = $this->getJson("/book/smile/availability?service_id={$service->id}&from=2026-12-17&to=2026-12-17")->json('slots.2026-12-17');
    expect(collect($free)->pluck('time'))->not->toContain('12:00');

    $this->travelTo(now()->addSeconds(301));
    $again = $this->getJson("/book/smile/availability?service_id={$service->id}&from=2026-12-17&to=2026-12-17")->json('slots.2026-12-17');
    expect(collect($again)->pluck('time'))->toContain('12:00');
});

it('refuses a wrong code and kills the code after five wrong attempts', function () {
    [$shop, , , $visit, $token, $code] = awaitingBooking();
    $wrong = $code === '000000' ? '111111' : '000000';

    foreach (range(1, 4) as $try) {
        $this->postJson("/book/smile/visit/{$token}/verify", ['code' => $wrong])->assertStatus(422)->assertJsonPath('reason', 'wrong_code')->assertJsonPath('verification.attemptsLeft', 5 - $try);
    }

    $this->postJson("/book/smile/visit/{$token}/verify", ['code' => $wrong])->assertStatus(422)->assertJsonPath('reason', 'too_many_attempts');
    $this->postJson("/book/smile/visit/{$token}/verify", ['code' => $code])->assertStatus(422)->assertJsonPath('reason', 'too_many_attempts');

    expect(freshVisit($shop, $visit)->isAwaitingVerification())->toBeTrue();

    $this->travel(61)->seconds();
    $this->postJson("/book/smile/visit/{$token}/resend")->assertOk();
    $this->postJson("/book/smile/visit/{$token}/verify", ['code' => lastVerificationCode($shop)])->assertOk()->assertJsonPath('visit.status', 'confirmed');
});

it('refuses a code that is not six digits', function () {
    [, , , , $token] = awaitingBooking();

    $this->postJson("/book/smile/visit/{$token}/verify", ['code' => '12ab'])->assertStatus(422)->assertJsonValidationErrors('code');
});

it('lets a new code be asked for at once', function () {
    [, , , , $token] = awaitingBooking();

    $this->postJson("/book/smile/visit/{$token}/resend")->assertOk()->assertJsonPath('visit.verification.resendsLeft', 1);
});

it('keeps resends a set time apart when one is configured, and two in all, each with a new code and a fresh five minutes', function () {
    config(['businessos.booking.verification_resend_seconds' => 60]);
    [$shop, , , $visit, $token, $first] = awaitingBooking();

    $this->postJson("/book/smile/visit/{$token}/resend")->assertStatus(422)->assertJsonPath('reason', 'cooldown');

    $this->travel(61)->seconds();
    $this->postJson("/book/smile/visit/{$token}/resend")->assertOk()->assertJsonPath('visit.verification.resendsLeft', 1);
    expect(freshVisit($shop, $visit)->verification_expires_at->equalTo(now()->addMinutes(5)))->toBeTrue();

    $this->travel(61)->seconds();
    $this->postJson("/book/smile/visit/{$token}/resend")->assertOk()->assertJsonPath('visit.verification.resendsLeft', 0);

    $this->travel(61)->seconds();
    $this->postJson("/book/smile/visit/{$token}/resend")->assertStatus(422)->assertJsonPath('reason', 'too_many_resends');

    expect(verificationTexts($shop)->where('kind', 'verification'))->toHaveCount(3);
    $this->postJson("/book/smile/visit/{$token}/verify", ['code' => $first])->assertStatus(422);
});

it('makes the booking real with the right code and then tells the team and the patient once', function () {
    [$shop, , , $visit, $token, $code] = awaitingBooking();

    $this->postJson("/book/smile/visit/{$token}/verify", ['code' => $code])->assertOk()->assertJsonPath('visit.status', 'confirmed')->assertJsonPath('visit.verification', null);

    $visit = freshVisit($shop, $visit);
    expect($visit->status)->toBe(AppointmentStatus::Confirmed)->and($visit->phone_verified_at)->not->toBeNull()->and($visit->verification_code_hash)->toBeNull();
    Notification::assertSentTimes(AppointmentNotification::class, 1);
    Mail::assertQueued(PatientAppointmentMail::class);
    expect(verificationTexts($shop)->pluck('kind')->all())->toBe(['verification']);

    $this->postJson("/book/smile/visit/{$token}/verify", ['code' => $code])->assertOk();
    Notification::assertSentTimes(AppointmentNotification::class, 1);
});

it('verifies from the text message link too', function () {
    [$shop, , , $visit, , $code] = awaitingBooking();
    $manage = ManageLink::tokenFor($visit);

    $this->get("/c/{$manage}")->assertInertia(fn ($page) => $page->where('visit.verification.attemptsLeft', 5)->has('verifyUrl')->has('resendUrl'));
    $this->postJson("/c/{$manage}/verify", ['code' => '000000'])->assertStatus(422);
    $this->postJson("/c/{$manage}/verify", ['code' => $code])->assertOk()->assertJsonPath('visit.status', 'confirmed');
    $this->postJson("/c/{$manage}/resend")->assertStatus(422);
});

it('leaves the visit pending after the code when the clinic confirms by hand', function () {
    [$shop, , , $visit, $token, $code] = awaitingBooking(['confirmation' => 'manual']);

    $this->postJson("/book/smile/visit/{$token}/verify", ['code' => $code])->assertOk()->assertJsonPath('visit.status', 'pending')->assertJsonPath('visit.verification', null);

    $visit = freshVisit($shop, $visit);
    expect($visit->status)->toBe(AppointmentStatus::Pending)->and($visit->isAwaitingVerification())->toBeFalse();
    Notification::assertSentTimes(AppointmentNotification::class, 1);
});

it('cancels an unverified booking after five minutes, quietly, and frees the time', function () {
    [$shop, $service, , $visit, $token, $code] = awaitingBooking();

    $this->travel(4)->minutes();
    $this->artisan('bookings:expire-unverified')->assertSuccessful();
    expect(freshVisit($shop, $visit)->status)->toBe(AppointmentStatus::Pending);

    $this->travel(61)->seconds();
    $this->artisan('bookings:expire-unverified')->assertSuccessful();

    $visit = freshVisit($shop, $visit);
    expect($visit->status)->toBe(AppointmentStatus::Cancelled)->and($visit->cancel_reason)->not->toBeNull();
    Notification::assertNothingSent();
    expect(verificationTexts($shop)->pluck('kind')->all())->toBe(['verification']);

    $this->postJson("/book/smile/visit/{$token}/verify", ['code' => $code])->assertStatus(422)->assertJsonPath('reason', 'expired');
    $this->postJson("/book/smile/visit/{$token}/resend")->assertStatus(422)->assertJsonPath('reason', 'expired');
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['date' => '2026-12-17', 'time' => '12:00', 'phone' => '599 11 22 33']))->assertCreated();
});

it('refuses a code after the five minutes even before the command has run', function () {
    [, , , , $token, $code] = awaitingBooking();

    $this->travelTo(now()->addSeconds(301));

    $this->postJson("/book/smile/visit/{$token}/verify", ['code' => $code])->assertStatus(422)->assertJsonPath('reason', 'expired');
});

it('keeps chat bookings instant', function () {
    Notification::fake();
    config(['services.sms.enabled' => true, 'services.sms.driver' => 'log']);
    [$shop, $service, $doctor] = publicClinic();

    $visit = inShop($shop, fn (): Appointment => app(AppointmentService::class)->book([
        'doctor_id' => $doctor->id,
        'service_id' => $service->id,
        'starts_at' => ClinicTime::at($shop, '2026-12-17', '12:00'),
        'patient_name' => 'Nino',
        'patient_phone' => '+995555123456',
    ], BookingAudience::Patient, AppointmentSource::Assistant));

    expect($visit->status)->toBe(AppointmentStatus::Confirmed)->and($visit->verification_expires_at)->toBeNull();
    Notification::assertSentTimes(AppointmentNotification::class, 1);
});

it('does not let the team confirm a visit that is still waiting for its code', function () {
    [$shop, , , $visit] = awaitingBooking();

    expect(fn () => inShop($shop, fn () => app(AppointmentService::class)->setStatus($visit, AppointmentStatus::Confirmed)))->toThrow(BookingRefused::class);
});

it('keeps an unverified booking out of the venue’s calendar and lists, and shows it once the code is entered', function () {
    [$shop, , , $visit, $token, $code] = awaitingBooking();
    $owner = inShop($shop, fn () => $shop->recipients(ShopRole::Owner)->first());
    $this->actingAs($owner);

    $calendar = fn () => $this->get(route('calendar.index', ['date' => '2026-12-17']));

    $calendar()->assertInertia(fn ($page) => $page->has('appointments', 0));
    expect(inShop($shop, fn () => Appointment::query()->count()))->toBe(0)
        ->and(inShop($shop, fn () => Appointment::query()->withoutGlobalScopes()->count()))->toBe(1);
    Notification::assertNothingSent();

    $this->postJson("/book/smile/visit/{$token}/verify", ['code' => $code])->assertOk();

    $calendar()->assertInertia(fn ($page) => $page->has('appointments', 1)->where('appointments.0.time', '12:00'));
    expect(inShop($shop, fn () => Appointment::query()->count()))->toBe(1);
    Notification::assertSentTimes(AppointmentNotification::class, 1);
});

it('never shows an unverified booking that ran out, and its patient pages still load', function () {
    [$shop, , , $visit, $token] = awaitingBooking();
    $owner = inShop($shop, fn () => $shop->recipients(ShopRole::Owner)->first());

    $this->get("/book/smile/visit/{$token}")->assertOk();
    $this->travelTo(now()->addSeconds(301));
    $this->artisan('bookings:expire-unverified')->assertSuccessful();

    $this->actingAs($owner)->get(route('calendar.index', ['date' => '2026-12-17', 'view' => 'week']))->assertInertia(fn ($page) => $page->has('appointments', 0));
    expect(inShop($shop, fn () => Appointment::query()->count()))->toBe(0);
    $this->get("/book/smile/visit/{$token}")->assertOk();
    Notification::assertNothingSent();
});
