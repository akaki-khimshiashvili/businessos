<?php

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\BookingAudience;
use App\Exceptions\BookingRefused;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Shop;
use App\Services\Booking\AppointmentService;
use App\Services\Booking\ClinicTime;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * The booking service's answer: the appointment, or why it was refused.
 *
 * @param  array<string, mixed>  $data  starts_at as "Y-m-d H:i" on the clinic's clock
 */
function tryBooking(Shop $shop, array $data, BookingAudience $audience = BookingAudience::Staff, bool $force = false): Appointment|string
{
    return inShop($shop, function () use ($shop, $data, $audience, $force): Appointment|string {
        try {
            return app(AppointmentService::class)->book(
                ['patient_name' => 'მარიამ', 'patient_phone' => '+995555000001', ...$data, 'starts_at' => ClinicTime::at($shop, ...explode(' ', $data['starts_at']))],
                $audience,
                $audience === BookingAudience::Patient ? AppointmentSource::Assistant : AppointmentSource::Staff,
                force: $force,
            );
        } catch (BookingRefused $refusal) {
            return $refusal->reason;
        }
    });
}

it('books from the calendar, adds the patient and keeps the price of the day', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 45, ['price' => 8000]);
    $doctor = clinicDoctor($shop, [$service]);

    $this->actingAs($owner)->post(route('appointments.store'), [
        'doctor_id' => $doctor->id, 'service_id' => $service->id, 'date' => '2026-12-15', 'time' => '11:00',
        'patient_name' => 'Mariam', 'patient_phone' => '555 12 34 56',
    ])->assertSessionHasNoErrors();

    $appointment = inShop($shop, fn () => Appointment::sole());
    expect($appointment->price)->toBe(8000)
        ->and($appointment->durationMinutes())->toBe(45)
        ->and($appointment->status)->toBe(AppointmentStatus::Confirmed)
        ->and(inShop($shop, fn () => Customer::sole()->phone))->toBe('+995555123456')
        ->and($appointment->customer_id)->not->toBeNull();
});

it('never gives one time to two people unless the team insists', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 60);
    $doctor = clinicDoctor($shop, [$service]);
    clinicVisit($doctor, '2026-12-15 11:00', 60);
    $data = ['doctor_id' => $doctor->id, 'service_id' => $service->id, 'date' => '2026-12-15', 'time' => '11:30', 'patient_name' => 'Ana'];
    $this->actingAs($owner);

    $this->post(route('appointments.store'), $data)->assertSessionHasErrors(['starts_at', 'force']);
    $this->post(route('appointments.store'), [...$data, 'force' => true])->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Appointment::count()))->toBe(2)
        // Patients and the assistant cannot force.
        ->and(tryBooking($shop, ['doctor_id' => $doctor->id, 'service_id' => $service->id, 'starts_at' => '2026-12-15 11:00'], BookingAudience::Patient, force: true))->toBe('taken');
});

it('keeps the same patient from being in two places', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 60);
    [$first, $second] = [clinicDoctor($shop, [$service]), clinicDoctor($shop, [$service])];

    tryBooking($shop, ['doctor_id' => $first->id, 'service_id' => $service->id, 'starts_at' => '2026-12-15 11:00']);
    $data = ['doctor_id' => $second->id, 'service_id' => $service->id, 'starts_at' => '2026-12-15 11:00'];

    expect(tryBooking($shop, $data))->toBe('patient_busy')
        ->and(tryBooking($shop, $data, force: true))->toBeInstanceOf(Appointment::class);
});

it('holds patients to the clinic’s limits and confirms by hand when asked', function () {
    [, $shop] = bookingClinic(['confirmation' => 'manual', 'max_upcoming_per_patient' => 1]);
    $service = clinicService($shop, 60);
    $doctor = clinicDoctor($shop, [$service]);
    $data = ['service_id' => $service->id, 'starts_at' => '2026-12-15 11:00'];

    $booked = tryBooking($shop, $data, BookingAudience::Patient);

    expect($booked->status)->toBe(AppointmentStatus::Pending)
        ->and($booked->doctor_id)->toBe($doctor->id)
        ->and(tryBooking($shop, [...$data, 'starts_at' => '2026-12-16 11:00'], BookingAudience::Patient))->toBe('too_many')
        ->and(tryBooking($shop, [...$data, 'starts_at' => '2026-12-16 11:00']))->toBeInstanceOf(Appointment::class)
        // Only offered times.
        ->and(tryBooking($shop, [...$data, 'starts_at' => '2026-12-17 11:07', 'patient_phone' => '+995555000009'], BookingAudience::Patient))->toBe('not_a_slot');
});

it('gives a patient without a preference the doctor the clinic’s rule picks', function (string $rule, int $expected) {
    [, $shop] = bookingClinic(['assignment' => $rule]);
    $service = clinicService($shop, 60);
    $doctors = [clinicDoctor($shop, [$service], ['position' => 1]), clinicDoctor($shop, [$service], ['position' => 2])];
    clinicVisit($doctors[0], '2026-12-15 15:00', 60);

    $booked = tryBooking($shop, ['service_id' => $service->id, 'starts_at' => '2026-12-15 11:00']);

    expect($booked->doctor_id)->toBe($doctors[$expected]->id);
})->with([['least_busy', 1], ['order', 0]]);

it('lets a patient cancel only with enough notice', function () {
    [, $shop] = bookingClinic(['cancel_notice_hours' => 48]);
    $doctor = clinicDoctor($shop, [clinicService($shop)]);
    $visit = clinicVisit($doctor, '2026-12-15 11:00');

    expect(fn () => inShop($shop, fn () => app(AppointmentService::class)->cancel($visit, BookingAudience::Patient)))
        ->toThrow(BookingRefused::class);

    inShop($shop, fn () => app(AppointmentService::class)->cancel($visit));

    expect(inShop($shop, fn () => $visit->fresh()->status))->toBe(AppointmentStatus::Cancelled);
});

it('follows the status steps and restores a cancelled visit only into a free time', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [clinicService($shop)]);
    $visit = clinicVisit($doctor, '2026-12-15 11:00', 30, ['status' => AppointmentStatus::Cancelled]);
    $other = clinicVisit($doctor, '2026-12-15 11:00', 30, ['patient_phone' => '+995555000002']);
    $this->actingAs($owner);

    $this->patch(route('appointments.status', $visit), ['status' => 'completed'])->assertSessionHasErrors('status');
    $this->patch(route('appointments.status', $visit), ['status' => 'confirmed'])->assertSessionHasErrors('status');
    $this->post(route('appointments.cancel', $other), ['reason' => 'Called'])->assertSessionHasNoErrors();
    $this->patch(route('appointments.status', $visit), ['status' => 'confirmed'])->assertSessionHasNoErrors();
    $this->patch(route('appointments.status', $visit), ['status' => 'arrived'])->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => $visit->fresh()->status))->toBe(AppointmentStatus::Arrived)
        ->and(inShop($shop, fn () => $other->fresh()->cancel_reason))->toBe('Called');
});

it('moves a visit, remembering who it was with', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    [$first, $second] = [clinicDoctor($shop, [$service]), clinicDoctor($shop, [$service])];
    $visit = clinicVisit($first, '2026-12-15 11:00', 30, ['service_id' => $service->id]);
    $this->actingAs($owner);

    $this->put(route('appointments.update', $visit), ['doctor_id' => $second->id, 'date' => '2026-12-16', 'time' => '12:00'])->assertSessionHasNoErrors();
    $moved = inShop($shop, fn () => $visit->fresh());

    expect($moved->doctor_id)->toBe($second->id)
        ->and($moved->original_doctor_id)->toBe($first->id)
        ->and(ClinicTime::local($shop, $moved->starts_at)->format('Y-m-d H:i'))->toBe('2026-12-16 12:00');

    // Only the note changes: no availability check.
    $this->put(route('appointments.update', $visit), ['note' => 'Brings an x-ray'])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $visit->fresh()->note))->toBe('Brings an x-ray');
});

it('shows the calendar, a service’s free times and an appointment’s history', function () {
    [$owner, $shop] = bookingClinic(['days_ahead' => 10]);
    $service = clinicService($shop, 60);
    $doctor = clinicDoctor($shop, [$service]);
    clinicVisit($doctor, '2026-12-10 11:00', 60, ['status' => AppointmentStatus::NoShow, 'patient_phone' => '+995555000001']);
    $visit = clinicVisit($doctor, '2026-12-15 11:00', 60, ['patient_phone' => '+995555000001']);
    $this->actingAs($owner);

    $this->get(route('calendar.index', ['date' => '2026-12-15']))->assertInertia(fn (Assert $page) => $page
        ->component('Calendar/Index', false)
        ->has('days', 7)->has('doctors', 1)->has('appointments', 1)
        ->where('appointments.0.time', '11:00')
        ->where('checklist.done', true)
        ->where('attention.count', 0));

    $this->get(route('services.calendar', [$service, 'doctor' => $doctor->id, 'date' => '2026-12-15']))->assertInertia(fn (Assert $page) => $page
        ->component('Services/Calendar', false)
        ->where('pages', 2)->has('days', 7)->has('best', 6)
        ->where('doctors.0.cells.1.booked', 1)
        ->has('selected.slots', 12));

    $this->getJson(route('appointments.show', $visit))->assertOk()
        ->assertJsonPath('noShows', 1)->assertJsonCount(1, 'history')
        ->assertJsonPath('message.tel', 'tel:+995555000001')->assertJsonPath('message.canSend', false);

    $this->getJson(route('appointments.slots', ['service_id' => $service->id, 'date' => '2026-12-15', 'appointment_id' => $visit->id]))
        ->assertOk()->assertJsonCount(15, 'slots');
    $this->getJson(route('appointments.patients', ['q' => 'zz']))->assertOk()->assertJsonCount(0, 'patients');
});

it('keeps one clinic’s calendar out of another’s reach, and shops out altogether', function () {
    [, $other] = bookingClinic();
    $theirService = clinicService($other);
    $theirDoctor = clinicDoctor($other, [$theirService]);
    $theirs = clinicVisit($theirDoctor, '2026-12-15 11:00');
    [$owner, $shop] = bookingClinic();
    $mine = clinicDoctor($shop, []);
    $this->actingAs($owner);

    $this->getJson(route('appointments.show', $theirs))->assertNotFound();
    $this->put(route('doctors.update', $theirDoctor), ['name' => 'X', 'color' => 'blue'])->assertNotFound();
    $this->post(route('appointments.store'), [
        'doctor_id' => $theirDoctor->id, 'service_id' => $theirService->id, 'date' => '2026-12-15', 'time' => '12:00', 'patient_name' => 'X',
    ])->assertSessionHasErrors(['doctor_id', 'service_id']);
    $this->put(route('doctors.update', $mine), ['name' => 'X', 'color' => 'blue', 'services' => [['id' => $theirService->id]]])
        ->assertSessionHasErrors('services.0.id');

    [$shopOwner] = ownerWithShop();
    $this->actingAs($shopOwner)->get(route('calendar.index'))->assertNotFound();
});

it('gives a repeated request the first visit instead of refusing it as taken, and tells the clinic once', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    $doctor = clinicDoctor($shop, [$service]);
    $data = ['doctor_id' => $doctor->id, 'service_id' => $service->id, 'starts_at' => ClinicTime::at($shop, '2026-12-15', '11:00'), 'patient_name' => 'Ana', 'patient_phone' => '+995555000001', 'idempotency_key' => 'twice'];

    $first = inShop($shop, fn () => app(AppointmentService::class)->book($data, BookingAudience::Patient, AppointmentSource::Online));
    $second = inShop($shop, fn () => app(AppointmentService::class)->book($data, BookingAudience::Patient, AppointmentSource::Online));

    expect($second->id)->toBe($first->id)
        ->and($second->wasRecentlyCreated)->toBeFalse()
        ->and(inShop($shop, fn () => Appointment::count()))->toBe(1);
});

it('lets one patient hold only one of two visits at the same time with different doctors', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    $first = clinicDoctor($shop, [$service]);
    $second = clinicDoctor($shop, [$service]);

    expect(tryBooking($shop, ['doctor_id' => $first->id, 'service_id' => $service->id, 'starts_at' => '2026-12-15 11:00']))->toBeInstanceOf(Appointment::class)
        ->and(tryBooking($shop, ['doctor_id' => $second->id, 'service_id' => $service->id, 'starts_at' => '2026-12-15 11:00']))->toBe('patient_busy');
});

it('sends the calendar the view this browser last used, unless the address names one', function () {
    [$owner] = bookingClinic();
    $this->actingAs($owner);

    $this->get(route('calendar.index'))->assertInertia(fn (Assert $page) => $page->where('view', 'day'));
    $this->withUnencryptedCookie('calendar_view', 'week')->get(route('calendar.index'))->assertInertia(fn (Assert $page) => $page->where('view', 'week'));
    $this->withUnencryptedCookie('calendar_view', 'week')->get(route('calendar.index', ['view' => 'day']))->assertInertia(fn (Assert $page) => $page->where('view', 'day'));
});
