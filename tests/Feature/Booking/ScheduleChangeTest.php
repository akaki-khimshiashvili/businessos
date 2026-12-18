<?php

use App\Enums\AttentionReason;
use App\Models\Appointment;
use App\Models\TimeOff;
use App\Services\Booking\ClinicTime;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Time off for the whole of Tuesday the 15th.
 *
 * @return array<string, mixed>
 */
function awayTuesday(int $doctorId, string $reason = 'sick'): array
{
    return ['doctor_id' => $doctorId, 'reason' => $reason, 'from_date' => '2026-12-15', 'to_date' => '2026-12-15'];
}

it('flags appointments a change spoils, and unflags them when it is undone', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [$service = clinicService($shop)]);
    $visit = clinicVisit($doctor, '2026-12-15 11:00', 30, ['service_id' => $service->id]);
    $flag = fn (): ?AttentionReason => inShop($shop, fn () => $visit->fresh()->attention);
    $this->actingAs($owner);

    $this->post(route('time-off.store'), awayTuesday($doctor->id, 'vacation'))->assertSessionHasNoErrors()->assertRedirect(route('calendar.index', ['reassign' => $doctor->id]));
    expect($flag())->toBe(AttentionReason::DoctorOff);
    $this->delete(route('time-off.destroy', inShop($shop, fn () => TimeOff::sole())));
    expect($flag())->toBeNull();

    $this->put(route('doctors.hours', $doctor), ['hours' => [['weekday' => 2, 'start' => '12:00', 'end' => '18:00']], 'confirm' => true]);
    expect($flag())->toBe(AttentionReason::OutsideHours);
    $this->post(route('doctors.dates.store', $doctor), ['date' => '2026-12-15', 'ranges' => [['start' => '10:00', 'end' => '18:00']], 'confirm' => true]);
    expect($flag())->toBeNull();

    $this->put(route('doctors.update', $doctor), ['name' => $doctor->name, 'color' => 'blue', 'services' => []]);
    expect($flag())->toBe(AttentionReason::ServiceNotOffered);
    $this->put(route('doctors.update', $doctor), ['name' => $doctor->name, 'color' => 'blue', 'services' => [['id' => $service->id]]]);

    $this->patch(route('doctors.active', $doctor), ['is_active' => false]);
    expect($flag())->toBe(AttentionReason::DoctorInactive);
    $this->patch(route('doctors.active', $doctor), ['is_active' => true]);

    $this->post(route('time-off.store'), [...awayTuesday($doctor->id, 'holiday'), 'doctor_id' => null]);
    expect($flag())->toBe(AttentionReason::ClinicClosed);

    // Nothing is moved or deleted by itself.
    expect(inShop($shop, fn () => $visit->fresh()->starts_at->equalTo($visit->starts_at)))->toBeTrue();
});

it('plans a move at the same time, then another time, then a call, counting earlier moves', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 60);
    $sick = clinicDoctor($shop, [$service]);
    $free = clinicDoctor($shop, [$service]);
    // Both at 11:00: the free doctor can take only one of them.
    $first = clinicVisit($sick, '2026-12-15 11:00', 60, ['service_id' => $service->id, 'patient_phone' => '+995555000001']);
    $second = clinicVisit($sick, '2026-12-15 11:00', 60, ['service_id' => $service->id, 'patient_phone' => '+995555000002']);
    $custom = clinicVisit($sick, '2026-12-15 14:00', 60);
    $this->actingAs($owner);
    $this->post(route('time-off.store'), awayTuesday($sick->id))->assertSessionHasNoErrors();

    $items = $this->getJson(route('appointments.reassignment.preview', ['doctor' => $sick->id]))->assertOk()->json('items');

    expect(array_column($items, 'action'))->toBe(['move', 'reschedule', 'call'])
        ->and($items[0]['doctorId'])->toBe($free->id)
        ->and($items[0]['time'])->toBe('11:00')
        ->and($items[1]['date'])->toBe('2026-12-14')
        ->and($items[2]['message']['tel'])->not->toBeNull();

    $this->post(route('appointments.reassignment.apply'), ['items' => [
        ['appointment_id' => $first->id, 'action' => 'move', 'doctor_id' => $free->id],
        // Taken by the move above: refused at apply time.
        ['appointment_id' => $second->id, 'action' => 'move', 'doctor_id' => $free->id],
    ]])->assertSessionHasErrors('items');

    $moved = inShop($shop, fn () => Appointment::findOrFail($first->id));
    expect($moved->doctor_id)->toBe($free->id)
        ->and($moved->original_doctor_id)->toBe($sick->id)
        ->and($moved->attention)->toBeNull()
        ->and(inShop($shop, fn () => Appointment::findOrFail($second->id))->attention)->toBe(AttentionReason::DoctorOff)
        ->and(inShop($shop, fn () => $custom->fresh())->attention)->toBe(AttentionReason::DoctorOff);

    $this->post(route('appointments.reassignment.apply'), ['items' => [
        ['appointment_id' => $second->id, 'action' => 'reschedule', 'doctor_id' => $free->id, 'date' => '2026-12-16', 'time' => '10:00'],
    ]])->assertSessionHasNoErrors();
    expect(ClinicTime::local($shop, inShop($shop, fn () => Appointment::findOrFail($second->id))->starts_at)->format('d H:i'))->toBe('16 10:00');
});

it('moves a sick doctor’s visits by itself only at the same time, when the clinic chose that', function () {
    [$owner, $shop] = bookingClinic(['sick_policy' => 'auto_same_time']);
    $service = clinicService($shop, 60);
    $sick = clinicDoctor($shop, [$service]);
    $free = clinicDoctor($shop, [$service]);
    $movable = clinicVisit($sick, '2026-12-15 11:00', 60, ['service_id' => $service->id, 'patient_phone' => '+995555000001']);
    clinicVisit($free, '2026-12-15 14:00', 60);
    $stuck = clinicVisit($sick, '2026-12-15 14:00', 60, ['service_id' => $service->id, 'patient_phone' => '+995555000002']);

    $this->actingAs($owner)->post(route('time-off.store'), awayTuesday($sick->id))->assertSessionHasNoErrors();

    $moved = inShop($shop, fn () => $movable->fresh());
    $left = inShop($shop, fn () => $stuck->fresh());
    expect($moved->doctor_id)->toBe($free->id)
        ->and($moved->starts_at->equalTo($movable->starts_at))->toBeTrue()
        ->and($left->doctor_id)->toBe($sick->id)
        ->and($left->attention)->toBe(AttentionReason::DoctorOff);
});

it('keeps booking rules and doctors to the owner', function () {
    [$owner, $shop] = bookingClinic();
    $this->actingAs($owner);

    $this->put(route('booking.settings.update'), ['days_ahead' => 3, 'hours' => [['weekday' => 1, 'start' => '09:00', 'end' => '13:00']]])->assertSessionHasNoErrors();
    $this->put(route('booking.settings.update'), ['hours' => [['weekday' => 1, 'start' => '13:00', 'end' => '09:00']]])->assertSessionHasErrors('hours');
    $this->put(route('booking.settings.update'), ['days_ahead' => 500])->assertSessionHasErrors('days_ahead');
    $this->get(route('booking.settings'))->assertInertia(fn (Assert $page) => $page->component('Booking/Settings', false)
        ->where('rules.days_ahead', 3)->has('rules.hours', 1));

    $doctor = clinicDoctor($shop, []);
    $this->actingAs(staffOf($shop));
    $this->get(route('booking.settings'))->assertForbidden();
    $this->put(route('booking.settings.update'), ['days_ahead' => 3])->assertForbidden();
    $this->get(route('doctors.index'))->assertOk();
    $this->put(route('doctors.hours', $doctor), ['hours' => []])->assertForbidden();
    $this->post(route('time-off.store'), [...awayTuesday($doctor->id), 'doctor_id' => null])->assertForbidden();
    $this->post(route('time-off.store'), awayTuesday($doctor->id))->assertSessionHasNoErrors();
    $this->get(route('calendar.index'))->assertOk();
});
