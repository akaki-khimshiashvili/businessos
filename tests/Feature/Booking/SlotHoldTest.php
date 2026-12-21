<?php

use App\Enums\AppointmentSource;
use App\Enums\BookingAudience;
use App\Exceptions\BookingRefused;
use App\Models\Appointment;
use App\Models\Shop;
use App\Models\SlotHold;
use App\Models\User;
use App\Services\Booking\AppointmentService;
use App\Services\Booking\ClinicTime;

/** What a patient from the website or the chat gets: the visit, or the reason it was refused. */
function patientTry(Shop $shop, array $data, BookingAudience $audience): Appointment|string
{
    return inShop($shop, function () use ($shop, $data, $audience): Appointment|string {
        try {
            return app(AppointmentService::class)->book(
                ['patient_name' => 'მარიამ', 'patient_phone' => '+995555000001', ...$data, 'starts_at' => ClinicTime::at($shop, ...explode(' ', $data['starts_at']))],
                $audience,
                AppointmentSource::Assistant,
            );
        } catch (BookingRefused $refusal) {
            return $refusal->reason;
        }
    });
}

function hold(User $user, string $ref = 'new', string $date = '2026-12-15', string $time = '11:30', array $extra = []): array
{
    return ['ref' => $ref, 'date' => $date, 'time' => $time, ...$extra];
}

function colleague(Shop $shop): User
{
    return User::factory()->owner($shop)->create();
}

it('holds a time for the person working it out', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    $doctor = clinicDoctor($shop, [$service]);

    $this->actingAs($owner)->postJson(route('appointments.holds.store'), hold($owner, extra: ['doctor_id' => $doctor->id, 'service_id' => $service->id]))->assertOk();

    expect(inShop($shop, fn () => SlotHold::count()))->toBe(1);
});

it('keeps one hold per form, moving it when another time is picked', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    $doctor = clinicDoctor($shop, [$service]);

    foreach (['11:30', '12:00'] as $time) {
        $this->actingAs($owner)->postJson(route('appointments.holds.store'), hold($owner, time: $time, extra: ['doctor_id' => $doctor->id, 'service_id' => $service->id]))->assertOk();
    }

    $holds = inShop($shop, fn () => SlotHold::all());
    expect($holds)->toHaveCount(1)->and($holds->first()->starts_at->setTimezone('Asia/Tbilisi')->format('H:i'))->toBe('12:00');
});

it('keeps a held time from the website and the chat', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    $doctor = clinicDoctor($shop, [$service]);

    $this->actingAs($owner)->postJson(route('appointments.holds.store'), hold($owner, extra: ['doctor_id' => $doctor->id, 'service_id' => $service->id]))->assertOk();
    auth()->logout();

    expect(patientTry($shop, ['doctor_id' => $doctor->id, 'service_id' => $service->id, 'starts_at' => '2026-12-15 11:30'], BookingAudience::Patient))->toBe('held');
});

it('keeps a held time out of the free times patients are offered', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    $doctor = clinicDoctor($shop, [$service]);
    $free = fn () => $this->actingAs(colleague($shop))->getJson(route('appointments.slots', ['service_id' => $service->id, 'date' => '2026-12-15', 'doctor_id' => $doctor->id]))->json('slots.*.time');

    expect($free())->toContain('11:30');

    $this->actingAs($owner)->postJson(route('appointments.holds.store'), hold($owner, extra: ['doctor_id' => $doctor->id, 'service_id' => $service->id]))->assertOk();

    expect($free())->not->toContain('11:30');
});

it('does not hold back the person who holds it', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    $doctor = clinicDoctor($shop, [$service]);

    $this->actingAs($owner)->postJson(route('appointments.holds.store'), hold($owner, extra: ['doctor_id' => $doctor->id, 'service_id' => $service->id]))->assertOk();

    $this->actingAs($owner)->post(route('appointments.store'), [
        'doctor_id' => $doctor->id, 'service_id' => $service->id, 'date' => '2026-12-15', 'time' => '11:30', 'patient_name' => 'Mariam', 'patient_phone' => '555 12 34 56',
    ])->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Appointment::count()))->toBe(1)->and(inShop($shop, fn () => SlotHold::count()))->toBe(0);
});

it('tells a colleague the time is held, and lets them book it anyway on purpose', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    $doctor = clinicDoctor($shop, [$service]);
    $other = colleague($shop);

    $this->actingAs($owner)->postJson(route('appointments.holds.store'), hold($owner, extra: ['doctor_id' => $doctor->id, 'service_id' => $service->id]))->assertOk();

    $this->actingAs($other)->postJson(route('appointments.holds.store'), hold($other, extra: ['doctor_id' => $doctor->id, 'service_id' => $service->id]))
        ->assertStatus(409)->assertJsonPath('reason', 'held');

    $payload = ['doctor_id' => $doctor->id, 'service_id' => $service->id, 'date' => '2026-12-15', 'time' => '11:30', 'patient_name' => 'Mariam', 'patient_phone' => '555 12 34 56'];
    $this->actingAs($other)->post(route('appointments.store'), $payload)->assertSessionHasErrors('starts_at');
    $this->actingAs($other)->post(route('appointments.store'), [...$payload, 'force' => true])->assertSessionHasNoErrors();
});

it('refuses to hold a time that is already booked', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    $doctor = clinicDoctor($shop, [$service]);
    clinicVisit($doctor, '2026-12-15 11:30');

    $this->actingAs($owner)->postJson(route('appointments.holds.store'), hold($owner, extra: ['doctor_id' => $doctor->id, 'service_id' => $service->id]))
        ->assertStatus(409)->assertJsonPath('reason', 'taken');
});

it('lets a hold go on release and when it lapses', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    $doctor = clinicDoctor($shop, [$service]);
    $payload = hold($owner, extra: ['doctor_id' => $doctor->id, 'service_id' => $service->id]);

    $this->actingAs($owner)->postJson(route('appointments.holds.store'), $payload)->assertOk();
    $this->actingAs($owner)->postJson(route('appointments.holds.destroy'), ['ref' => 'new'])->assertOk();
    expect(inShop($shop, fn () => SlotHold::count()))->toBe(0);

    $this->actingAs($owner)->postJson(route('appointments.holds.store'), $payload)->assertOk();
    $this->travel(SlotHold::MINUTES + 1)->minutes();

    expect(patientTry($shop, ['doctor_id' => $doctor->id, 'service_id' => $service->id, 'starts_at' => '2026-12-15 11:30'], BookingAudience::Patient))->toBeInstanceOf(Appointment::class);
});

it('keeps a time held while a visit is being moved', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    $doctor = clinicDoctor($shop, [$service]);
    $visit = clinicVisit($doctor, '2026-12-15 10:00', 30, ['service_id' => $service->id]);

    $this->actingAs($owner)->postJson(route('appointments.holds.store'), hold($owner, "move:{$visit->id}", extra: ['doctor_id' => $doctor->id, 'appointment_id' => $visit->id]))->assertOk();
    auth()->logout();

    expect(patientTry($shop, ['doctor_id' => $doctor->id, 'service_id' => $service->id, 'starts_at' => '2026-12-15 11:30'], BookingAudience::Patient))->toBe('held');
});

it('still offers the holder their own held time', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    $doctor = clinicDoctor($shop, [$service]);

    $this->actingAs($owner)->postJson(route('appointments.holds.store'), hold($owner, extra: ['doctor_id' => $doctor->id, 'service_id' => $service->id]))->assertOk();

    $this->actingAs($owner)->getJson(route('appointments.slots', ['service_id' => $service->id, 'date' => '2026-12-15', 'doctor_id' => $doctor->id]))
        ->assertJsonFragment(['time' => '11:30']);
});

it('holds a time against the website even for a team member signed in on the same browser', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    $doctor = clinicDoctor($shop, [$service]);

    $this->actingAs($owner)->postJson(route('appointments.holds.store'), hold($owner, time: '15:00', extra: ['doctor_id' => $doctor->id, 'service_id' => $service->id]))->assertOk();

    expect(patientTry($shop, ['doctor_id' => $doctor->id, 'service_id' => $service->id, 'starts_at' => '2026-12-15 15:00'], BookingAudience::Patient))->toBe('held');
});

it('reserves a time for ten minutes with no form open, and lets it go by itself', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    $doctor = clinicDoctor($shop, [$service]);
    $payload = hold($owner, time: '15:00', extra: ['doctor_id' => $doctor->id, 'service_id' => $service->id, 'label' => 'Nana']);
    $book = fn () => patientTry($shop, ['doctor_id' => $doctor->id, 'service_id' => $service->id, 'starts_at' => '2026-12-15 15:00'], BookingAudience::Patient);

    $ref = $this->actingAs($owner)->postJson(route('appointments.holds.reserve'), $payload)->assertOk()->json('ref');

    expect($ref)->toStartWith(SlotHold::RESERVED_PREFIX)->and($book())->toBe('held');

    $this->travel(9)->minutes();
    expect($book())->toBe('held');

    $this->travel(2)->minutes();
    expect($book())->toBeInstanceOf(Appointment::class);
});

it('shows a reservation on the calendar and lets the person release it', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    $doctor = clinicDoctor($shop, [$service]);

    $ref = $this->actingAs($owner)->postJson(route('appointments.holds.reserve'), hold($owner, time: '15:00', extra: ['doctor_id' => $doctor->id, 'service_id' => $service->id, 'label' => 'Nana']))->json('ref');

    $this->actingAs($owner)->get(route('calendar.index', ['date' => '2026-12-15']))->assertInertia(fn ($page) => $page
        ->has('holds', 1)->where('holds.0.reserved', true)->where('holds.0.label', 'Nana')->where('holds.0.mine', true));

    $this->actingAs($owner)->postJson(route('appointments.holds.destroy'), ['ref' => $ref])->assertOk();
    expect(inShop($shop, fn () => SlotHold::count()))->toBe(0);
});

it('hides a reserved time on the clinic page and offers it again once it is released', function () {
    [$shop, $service, $doctor] = publicClinic();
    $staff = colleague($shop);
    $free = fn () => $this->getJson('/book/smile/availability?service_id='.$service->id.'&doctor_id='.$doctor->id.'&from=2026-12-15&to=2026-12-15')->assertOk()->json('slots.2026-12-15.*.time');

    expect($free())->toContain('11:30');

    $reserved = $this->actingAs($staff)->postJson(route('appointments.holds.reserve'), ['doctor_id' => $doctor->id, 'date' => '2026-12-15', 'time' => '11:30', 'service_id' => $service->id])->assertOk()->json();
    auth()->logout();

    expect($free())->not->toContain('11:30');

    $this->actingAs($staff)->postJson(route('appointments.holds.destroy'), ['ref' => $reserved['ref']])->assertOk();
    auth()->logout();

    expect($free())->toContain('11:30');
});
