<?php

use App\Models\Appointment;

/*
| Doctors may start visits at different intervals (every 30 / every 20 minutes) and take different times for the same
| service. Moving a visit between them must follow the receiving doctor's own rules, with a clear message, never an error.
*/

/** Two doctors on one service: A every 30 minutes, 30 min per patient; B every 20 minutes, 45 min per patient. */
function twoRhythms(): array
{
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    $a = clinicDoctor($shop, [$service], ['slot_step_minutes' => 30, 'buffer_minutes' => 0]);
    $b = clinicDoctor($shop, [$service], ['slot_step_minutes' => 20, 'buffer_minutes' => 0]);
    inShop($shop, fn () => $b->services()->updateExistingPivot($service->id, ['duration_minutes' => 45]));

    return [$owner, $shop, $service, $a, $b];
}

function handOver($test, $visit, $service, $to, string $time)
{
    return $test->put(route('appointments.update', $visit), ['doctor_id' => $to->id, 'service_id' => $service->id, 'date' => '2026-12-15', 'time' => $time]);
}

it('offers each doctor times on their own interval', function () {
    [$owner, $shop, $service, $a, $b] = twoRhythms();
    $this->actingAs($owner);

    $times = fn ($doctor) => collect($this->getJson(route('appointments.slots', ['service_id' => $service->id, 'date' => '2026-12-15', 'doctor_id' => $doctor->id]))->json('slots'))->pluck('time')->take(4)->all();

    expect($times($a))->toBe(['10:00', '10:30', '11:00', '11:30'])
        ->and($times($b))->toBe(['10:00', '10:20', '10:40', '11:00']);
});

it('lets a visit go to a colleague with another interval, taking the colleague’s time per patient', function () {
    [$owner, $shop, $service, $a, $b] = twoRhythms();
    $visit = clinicVisit($a, '2026-12-15 10:30', 30, ['service_id' => $service->id]);
    $this->actingAs($owner);

    handOver($this, $visit, $service, $b, '10:30')->assertSessionHasNoErrors();

    $moved = inShop($shop, fn () => Appointment::findOrFail($visit->id));
    expect($moved->doctor_id)->toBe($b->id)
        ->and($moved->starts_at->setTimezone('Asia/Tbilisi')->format('H:i'))->toBe('10:30')
        ->and($moved->ends_at->setTimezone('Asia/Tbilisi')->format('H:i'))->toBe('11:15');
});

it('refuses with “time taken” (the owner may still force it), not an error, when the longer time overlaps the colleague’s next visit', function () {
    [$owner, $shop, $service, $a, $b] = twoRhythms();
    $visit = clinicVisit($a, '2026-12-15 10:30', 30, ['service_id' => $service->id]);
    clinicVisit($b, '2026-12-15 11:00', 30);
    $this->actingAs($owner);

    handOver($this, $visit, $service, $b, '10:30')->assertSessionHasErrors(['reason' => 'taken']);

    expect(inShop($shop, fn () => Appointment::findOrFail($visit->id))->doctor_id)->toBe($a->id);
});

it('does the same for a doctor handing over their own visit', function () {
    [, $shop, $service, $a, $b] = twoRhythms();
    $visit = clinicVisit($a, '2026-12-15 10:30', 30, ['service_id' => $service->id]);
    clinicVisit($b, '2026-12-15 11:00', 30);
    $this->actingAs(doctorUser($a));

    handOver($this, $visit, $service, $b, '10:30')->assertSessionHasErrors(['reason']);
    handOver($this, $visit, $service, $b, '11:30')->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Appointment::findOrFail($visit->id))->doctor_id)->toBe($b->id);
});

it('shows the colleague only the times that really fit their longer time per patient', function () {
    [$owner, $shop, $service, $a, $b] = twoRhythms();
    clinicVisit($b, '2026-12-15 11:00', 30);
    $this->actingAs($owner);

    $times = collect($this->getJson(route('appointments.slots', ['service_id' => $service->id, 'date' => '2026-12-15', 'doctor_id' => $b->id]))->json('slots'))->pluck('time');

    expect($times)->toContain('10:00')->not->toContain('10:20')->not->toContain('10:40')->toContain('11:30');
});
