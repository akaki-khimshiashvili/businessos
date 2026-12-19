<?php

use App\Enums\AppointmentStatus;
use App\Enums\ShopRole;
use App\Mail\PatientAppointmentMail;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Service;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\AppointmentNotification;
use App\Services\Booking\PublicBooking;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * A patient who booked on the page: the visit and the link they were given.
 *
 * @param  array<string, mixed>  $change
 * @return array{0: Shop, 1: Appointment, 2: string, 3: Service, 4: Doctor}
 */
function bookedOnline(array $rules = [], array $change = []): array
{
    [$shop, $service, $doctor] = publicClinic(['max_upcoming_per_patient' => 5, ...$rules]);
    $response = test()->postJson('/book/smile/appointments', bookingPayload($service, ['date' => '2026-12-17', 'time' => '12:00', 'email' => 'nino@example.com', ...$change]))->assertCreated();
    $visit = inShop($shop, fn (): Appointment => Appointment::query()->latest('id')->firstOrFail());

    return [$shop, $visit, last(explode('/', $response->json('manageUrl'))), $service, $doctor];
}

// --- The link ---

it('shows the patient their visit, and nothing of other patients', function () {
    [, , $token, , $doctor] = bookedOnline();
    clinicVisit($doctor, '2026-12-15 11:00', 30, ['patient_name' => 'Someone Else', 'patient_phone' => '+995599000000']);

    $response = $this->get("/book/smile/visit/{$token}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Book/Visit')
        ->where('visit.status', 'confirmed')
        ->where('visit.serviceName', 'Check-up')
        ->where('visit.date', '2026-12-17')
        ->where('visit.time', '12:00')
        ->where('visit.endTime', '12:30')
        ->where('visit.doctor.name', 'Dr Giorgi')
        ->where('visit.canChange', true)
        ->where('clinic.phone', '+995322000000'));

    expect($response->getContent())->not->toContain('Someone Else')->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Robots-Tag'))->toContain('noindex');
});

it('answers 404 to a wrong, malformed, other clinic’s or expired link', function () {
    [$shop, $visit, $token] = bookedOnline();

    $this->get('/book/smile/visit/'.str_repeat('a', 40))->assertNotFound();
    $this->get('/book/smile/visit/'.strtoupper($token))->assertNotFound();
    $this->get('/book/smile/visit/short')->assertNotFound();
    $this->get('/book/smile/visit/'.substr($token, 0, 39).(str_ends_with($token, '0') ? '1' : '0'))->assertNotFound();
    $this->postJson('/book/smile/visit/'.str_repeat('b', 40).'/cancel')->assertNotFound();

    [, $other] = bookingClinic();
    $other->update(['booking_slug' => 'other', 'booking_page_enabled' => true]);
    $this->get("/book/other/visit/{$token}")->assertNotFound();

    $this->get("/book/smile/visit/{$token}")->assertOk();
    $this->travelTo(now()->addDays(40));
    $this->get("/book/smile/visit/{$token}")->assertNotFound();
});

it('makes the same link for the same key, so the clinic’s emails can carry it', function () {
    [$shop, $visit, $token] = bookedOnline();

    expect(PublicBooking::tokenFor($shop->id, $visit->idempotency_key))->toBe($token);
});

it('throttles guessing of links', function () {
    publicClinic();

    foreach (range(1, 60) as $ignored) {
        $this->get('/book/smile/visit/'.str_repeat('c', 40))->assertNotFound();
    }

    $this->get('/book/smile/visit/'.str_repeat('c', 40))->assertStatus(429);
});

// --- Cancelling ---

it('cancels a visit before the notice time, tells the team, and does it again without harm', function () {
    Notification::fake();
    [$shop, $visit, $token] = bookedOnline();

    $this->postJson("/book/smile/visit/{$token}/cancel")->assertOk()->assertJsonPath('visit.status', 'cancelled');
    $this->postJson("/book/smile/visit/{$token}/cancel")->assertOk()->assertJsonPath('visit.status', 'cancelled');

    $fresh = inShop($shop, fn () => $visit->fresh());
    expect($fresh->status)->toBe(AppointmentStatus::Cancelled)->and($fresh->cancel_reason)->toBe('Cancelled by the patient online');
    Notification::assertSentTo($shop->recipients(ShopRole::Owner), AppointmentNotification::class, fn ($notification) => $notification->toArray(new stdClass)['event'] === 'patient_cancelled');
});

it('frees the time when the patient cancels', function () {
    [$shop, , $token, $service] = bookedOnline();

    $this->postJson("/book/smile/visit/{$token}/cancel")->assertOk();

    $this->getJson('/book/smile/availability?service_id='.$service->id.'&from=2026-12-17&to=2026-12-17')->assertJsonPath('days.2026-12-17', 16);
});

it('refuses to cancel inside the notice time and gives the clinic’s phone', function () {
    [, , $token] = bookedOnline(['cancel_notice_hours' => 100]);

    $this->postJson("/book/smile/visit/{$token}/cancel")->assertStatus(409)->assertJsonPath('reason', 'too_late')
        ->assertJsonPath('message', fn (string $message) => str_contains($message, '+995322000000'));
    $this->get("/book/smile/visit/{$token}")->assertInertia(fn (Assert $page) => $page->where('visit.status', 'confirmed')->where('visit.canChange', false));
});

it('keeps a finished or past visit read-only', function (AppointmentStatus $status) {
    [$shop, $visit, $token] = bookedOnline();
    inShop($shop, fn () => $visit->update(['status' => $status]));

    $this->postJson("/book/smile/visit/{$token}/cancel")->assertStatus(409);
    $this->postJson("/book/smile/visit/{$token}/reschedule", ['date' => '2026-12-18', 'time' => '12:00'])->assertStatus(409);
    $this->get("/book/smile/visit/{$token}")->assertInertia(fn (Assert $page) => $page->where('visit.canChange', false));
})->with([AppointmentStatus::Arrived, AppointmentStatus::Completed, AppointmentStatus::NoShow]);

// --- Moving ---

it('moves a visit to another free time with the same doctor, and tells the team', function () {
    Notification::fake();
    [$shop, $visit, $token, , $doctor] = bookedOnline();

    $this->postJson("/book/smile/visit/{$token}/reschedule", ['date' => '2026-12-18', 'time' => '15:30'])->assertOk()
        ->assertJsonPath('visit.date', '2026-12-18')->assertJsonPath('visit.time', '15:30');

    $fresh = inShop($shop, fn () => $visit->fresh());
    expect($fresh->doctor_id)->toBe($doctor->id)->and($fresh->status)->toBe(AppointmentStatus::Confirmed)
        ->and($fresh->starts_at->equalTo(CarbonImmutable::parse('2026-12-18 15:30', 'Asia/Tbilisi')))->toBeTrue();
    Notification::assertSentTo($shop->recipients(ShopRole::Owner), AppointmentNotification::class, fn ($notification) => $notification->toArray(new stdClass)['event'] === 'patient_moved');
});

it('asks a clinic that confirms by hand to confirm the new time', function () {
    [$shop, $visit, $token] = bookedOnline(['confirmation' => 'manual']);
    inShop($shop, fn () => $visit->update(['status' => AppointmentStatus::Confirmed]));

    $this->postJson("/book/smile/visit/{$token}/reschedule", ['date' => '2026-12-18', 'time' => '15:30'])->assertOk()->assertJsonPath('visit.status', 'pending');
});

it('lets a visit overlap its own old time when moved a little, and does nothing for the same time', function () {
    [$shop, $visit, $token] = bookedOnline();

    $this->postJson("/book/smile/visit/{$token}/reschedule", ['date' => '2026-12-17', 'time' => '12:00'])->assertOk()->assertJsonPath('visit.time', '12:00');
    $this->postJson("/book/smile/visit/{$token}/reschedule", ['date' => '2026-12-17', 'time' => '12:30'])->assertOk()->assertJsonPath('visit.time', '12:30');

    expect(inShop($shop, fn () => Appointment::query()->count()))->toBe(1);
});

it('offers the visit’s own time as free when moving it, and the other doctors’ times never', function () {
    [$shop, , $token, $service] = bookedOnline();
    $other = clinicDoctor($shop, [$service], ['name' => 'Dr Nino']);
    clinicVisit($other, '2026-12-17 13:00', 30);

    $times = collect($this->getJson("/book/smile/visit/{$token}/availability?from=2026-12-17&to=2026-12-17")->assertOk()->json('slots.2026-12-17'))->pluck('time');

    expect($times)->toContain('12:00')->toContain('13:00');
});

it('refuses to move to a time that is taken, off the grid, closed, or inside the notice time', function (array $to) {
    [$shop, , $token, , $doctor] = bookedOnline(['cancel_notice_hours' => 24]);
    clinicVisit($doctor, '2026-12-18 10:00', 30);

    $this->postJson("/book/smile/visit/{$token}/reschedule", $to)->assertStatus(409);
    expect(inShop($shop, fn () => Appointment::query()->where('public_token_hash', '!=', null)->first()->starts_at->equalTo(CarbonImmutable::parse('2026-12-17 12:00', 'Asia/Tbilisi'))))->toBeTrue();
})->with([
    'taken' => [['date' => '2026-12-18', 'time' => '10:00']],
    'off the grid' => [['date' => '2026-12-18', 'time' => '10:10']],
    'a closed day' => [['date' => '2026-12-20', 'time' => '10:00']],
    'too far ahead' => [['date' => '2027-03-01', 'time' => '10:00']],
]);

it('refuses to move a visit that is inside the notice time', function () {
    [, , $token] = bookedOnline(['cancel_notice_hours' => 100]);

    $this->postJson("/book/smile/visit/{$token}/reschedule", ['date' => '2026-12-18', 'time' => '15:30'])->assertStatus(409)->assertJsonPath('reason', 'too_late');
});

it('refuses to move a visit of a doctor who is no longer shown', function () {
    [$shop, , $token, , $doctor] = bookedOnline();
    inShop($shop, fn () => $doctor->update(['show_on_booking_page' => false]));

    $this->postJson("/book/smile/visit/{$token}/reschedule", ['date' => '2026-12-18', 'time' => '15:30'])->assertStatus(409)->assertJsonPath('reason', 'not_bookable');
});

// --- Calendar file ---

it('gives a calendar file with the visit’s time in UTC, place and doctor', function () {
    [, , $token] = bookedOnline();

    $response = $this->get("/book/smile/visit/{$token}/calendar.ics")->assertOk();
    $ics = $response->getContent();

    expect($response->headers->get('Content-Type'))->toContain('text/calendar')
        ->and($ics)->toContain("BEGIN:VCALENDAR\r\n")->toContain('DTSTART:20261217T080000Z')->toContain('DTEND:20261217T083000Z')
        ->toContain('SUMMARY:Check-up – Smile Clinic')->toContain('LOCATION:Smile Clinic\, Rustaveli 1')->toContain('Dr Giorgi')->toContain('STATUS:CONFIRMED')
        ->and($ics)->not->toContain("\n\n");
    expect(collect(explode("\r\n", $ics))->every(fn (string $line) => strlen($line) <= 75))->toBeTrue();
});

// --- Photos ---

it('serves a doctor’s photo only while the doctor is shown, with long cache headers', function () {
    Storage::fake(config('filesystems.default'));
    [$shop, , $doctor] = publicClinic();
    $this->actingAs(User::factory()->owner($shop)->create())->post(route('doctors.profile', $doctor), ['photo' => UploadedFile::fake()->image('d.jpg', 400, 300)->size(50)])->assertSessionHasNoErrors();
    auth()->logout();

    $response = $this->get("/book/smile/doctors/{$doctor->id}/photo")->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=86400');

    inShop($shop, fn () => $doctor->update(['show_on_booking_page' => false]));
    $this->get("/book/smile/doctors/{$doctor->id}/photo")->assertNotFound();
    inShop($shop, fn () => $doctor->update(['show_on_booking_page' => true, 'accepts_bookings' => false]));
    $this->get("/book/smile/doctors/{$doctor->id}/photo")->assertNotFound();
    $this->get('/book/smile/doctors/999999/photo')->assertNotFound();
});

it('never serves another clinic’s doctor photo', function () {
    Storage::fake(config('filesystems.default'));
    publicClinic();
    [, $other] = bookingClinic();
    $stranger = clinicDoctor($other, [], ['photo_path' => 'doctor-photos/'.$other->id.'/x.jpg']);
    Storage::disk(config('filesystems.default'))->put($stranger->photo_path, 'jpeg');

    $this->get("/book/smile/doctors/{$stranger->id}/photo")->assertNotFound();
});

// --- The clinic's side ---

it('shows an online booking in the calendar as booked online and tells the team', function () {
    Notification::fake();
    [$shop, $visit] = bookedOnline();
    $owner = $shop->recipients(ShopRole::Owner)->first();

    Notification::assertSentTo($owner, AppointmentNotification::class, fn ($notification) => $notification->toArray(new stdClass)['event'] === 'online_booking');
    $this->actingAs($owner)->get(route('appointments.show', $visit))->assertOk()->assertJsonPath('source', 'online');
});

it('tells the team that an online booking waits for confirmation', function () {
    Notification::fake();
    [$shop] = bookedOnline(['confirmation' => 'manual']);

    Notification::assertSentTo($shop->recipients(ShopRole::Owner), AppointmentNotification::class, fn ($notification) => $notification->toArray(new stdClass)['event'] === 'online_pending');
});

it('emails the patient when the request arrives, is confirmed, declined or cancelled by the clinic', function () {
    Mail::fake();
    [$shop, $visit] = bookedOnline(['confirmation' => 'manual']);
    $owner = $shop->recipients(ShopRole::Owner)->first();
    $kinds = fn () => Mail::queued(PatientAppointmentMail::class)->pluck('kind')->all();

    expect($kinds())->toBe(['received']);

    $this->actingAs($owner)->patch(route('appointments.status', $visit), ['status' => 'confirmed'])->assertSessionHasNoErrors();
    expect($kinds())->toBe(['received', 'confirmed']);

    $this->patch(route('appointments.status', $visit), ['status' => 'cancelled']);
    expect($kinds())->toBe(['received', 'confirmed', 'cancelled']);

    Mail::assertQueued(PatientAppointmentMail::class, fn (PatientAppointmentMail $mail) => $mail->hasTo('nino@example.com') && $mail->kind === 'received'
        && str_contains((string) $mail->manageUrl, '/book/smile/visit/') && $mail->clinicName === 'Smile Clinic');
});

it('emails a declined request as declined', function () {
    Mail::fake();
    [$shop, $visit] = bookedOnline(['confirmation' => 'manual']);
    $owner = $shop->recipients(ShopRole::Owner)->first();

    $this->actingAs($owner)->post(route('appointments.cancel', $visit), ['reason' => 'Busy'])->assertSessionHasNoErrors();

    expect(Mail::queued(PatientAppointmentMail::class)->pluck('kind')->all())->toBe(['received', 'declined']);
});

it('emails a patient whose visit the clinic moved', function () {
    Mail::fake();
    [$shop, $visit] = bookedOnline();
    $owner = $shop->recipients(ShopRole::Owner)->first();

    $this->actingAs($owner)->put(route('appointments.update', $visit), ['doctor_id' => $visit->doctor_id, 'date' => '2026-12-18', 'time' => '16:00']);

    expect(Mail::queued(PatientAppointmentMail::class)->pluck('kind')->all())->toContain('moved');
});

it('sends no email without an address, nor for visits the team booked', function () {
    Mail::fake();
    [$shop, $service, $doctor] = [...publicClinic()];
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['email' => null]))->assertCreated();
    $owner = $shop->recipients(ShopRole::Owner)->first();
    $team = clinicVisit($doctor, '2026-12-16 10:00', 30, ['patient_email' => 'x@example.com', 'status' => 'pending']);

    $this->actingAs($owner)->patch(route('appointments.status', $team), ['status' => 'confirmed']);

    Mail::assertNothingQueued();
});

it('writes the email in the language the patient used', function () {
    $mail = new PatientAppointmentMail('confirmed', 'Smile Clinic', '+995322000000', 'Rustaveli 1', 'Nino', 'Check-up', 'Dr Giorgi', '2026-12-17T12:00:00+04:00', 'https://example.test/x');

    app()->setLocale('en');
    $english = $mail->render();
    app()->setLocale('ka');
    $georgian = $mail->render();

    expect($english)->toContain('Your visit is confirmed')->toContain('17 December 2026, 12:00')->toContain('https://example.test/x')
        ->and($georgian)->not->toContain('Your visit is confirmed');
});
