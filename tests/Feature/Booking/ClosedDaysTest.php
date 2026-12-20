<?php

use App\Models\TimeOff;
use App\Services\Assistant\ClinicBooking;

/*
| Days the whole clinic rests (holidays) are marked one by one on a year calendar by the owner or an operator. They stop
| booking and the website, and the AI assistant is told about them.
*/

it('lets the owner and an operator close a day, and not a doctor', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);

    $this->actingAs($owner)->post(route('closed-days.store'), ['date' => '2026-12-25', 'reason' => 'holiday', 'note' => 'Christmas'])->assertSessionHasNoErrors();
    $this->actingAs(staffOf($shop))->post(route('closed-days.store'), ['date' => '2026-12-26'])->assertSessionHasNoErrors();
    $this->actingAs(doctorUser($doctor))->post(route('closed-days.store'), ['date' => '2026-12-27'])->assertForbidden();

    expect(inShop($shop, fn () => TimeOff::query()->whereNull('doctor_id')->count()))->toBe(2);
});

it('lists the year’s closed days with their reason, and the visits each day holds', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    clinicVisit($doctor, '2026-12-25 11:00');
    $this->actingAs($owner)->post(route('closed-days.store'), ['date' => '2026-12-25', 'reason' => 'holiday', 'note' => 'Christmas']);

    $this->getJson(route('closed-days.index'))->assertOk()
        ->assertJsonPath('year', 2026)
        ->assertJsonPath('days.0.date', '2026-12-25')->assertJsonPath('days.0.reason', 'holiday')->assertJsonPath('days.0.note', 'Christmas')
        ->assertJsonPath('visits.2026-12-25', 1);
});

it('keeps closed days to this year, from today on, one closure per day', function () {
    [$owner, $shop] = bookingClinic();
    $this->actingAs($owner);

    $this->post(route('closed-days.store'), ['date' => '2026-12-13'])->assertSessionHasErrors('date');
    $this->post(route('closed-days.store'), ['date' => '2027-01-02'])->assertSessionHasErrors('date');
    $this->post(route('closed-days.store'), ['date' => '2026-12-31'])->assertSessionHasNoErrors();
    $this->post(route('closed-days.store'), ['date' => '2026-12-31'])->assertSessionHasErrors('date');
});

it('stops booking on a closed day and opens it again when the day is removed', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop);
    $doctor = clinicDoctor($shop, [$service]);
    $this->actingAs($owner);
    $slots = fn () => $this->getJson(route('appointments.slots', ['service_id' => $service->id, 'date' => '2026-12-16', 'doctor_id' => $doctor->id]))->json('slots');

    expect($slots())->not->toBeEmpty();

    $this->post(route('closed-days.store'), ['date' => '2026-12-16'])->assertSessionHasNoErrors();
    expect($slots())->toBeEmpty();

    $id = $this->getJson(route('closed-days.index'))->json('days.0.id');
    $this->actingAs(staffOf($shop))->delete(route('time-off.destroy', $id))->assertRedirect();
    $this->actingAs($owner);
    expect($slots())->not->toBeEmpty();
});

it('tells the AI assistant which days the clinic is closed', function () {
    [$owner, $shop] = bookingClinic();
    $this->actingAs($owner)->post(route('closed-days.store'), ['date' => '2026-12-31', 'note' => 'New Year’s Eve']);

    $text = inShop($shop, fn () => app(ClinicBooking::class)->closedDays($shop));

    expect($text)->toContain('CLOSED')->toContain('2026-12-31')->toContain('New Year’s Eve');
    expect(inShop($shop, fn () => TimeOff::query()->delete()))->toBeGreaterThan(0);
    expect(inShop($shop, fn () => app(ClinicBooking::class)->closedDays($shop)))->toBe('');
});
