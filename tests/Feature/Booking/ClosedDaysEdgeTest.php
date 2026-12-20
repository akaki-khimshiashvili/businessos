<?php

use App\Enums\BookingAudience;
use App\Exceptions\BookingRefused;
use App\Models\Appointment;
use App\Models\TimeOff;
use App\Models\User;
use App\Services\Assistant\ClinicBooking;
use App\Services\Booking\AppointmentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/*
| Closed days at the edges: ranges, parts of a day, the clinic's clock, the turn of the year, visits already booked, the
| public booking page, and every way a request can be wrong.
*/

function closeDay(string $date, array $with = []): void
{
    test()->post(route('closed-days.store'), ['date' => $date, ...$with]);
}

function closedDays(): array
{
    return test()->getJson(route('closed-days.index'))->json('days');
}

it('shows each day of a longer closure, tells where it began and ended, and keeps to this year', function () {
    [$owner, $shop] = bookingClinic();
    $this->actingAs($owner)->post(route('time-off.store'), ['doctor_id' => null, 'reason' => 'vacation', 'from_date' => '2026-12-29', 'to_date' => '2027-01-03']);

    $days = collect(closedDays());

    expect($days->pluck('date')->all())->toBe(['2026-12-29', '2026-12-30', '2026-12-31'])
        ->and($days->first()['from'])->toBe('2026-12-29')->and($days->first()['to'])->toBe('2027-01-03')
        ->and($days->pluck('id')->unique()->count())->toBe(1);
});

it('does not show a closure of part of a day as a closed day, but the assistant hears of it', function () {
    [$owner, $shop] = bookingClinic();
    $this->actingAs($owner)->post(route('time-off.store'), ['doctor_id' => null, 'reason' => 'training', 'from_date' => '2026-12-17', 'to_date' => '2026-12-17', 'from_time' => '13:00', 'to_time' => '15:00', 'note' => 'Staff meeting']);

    $text = inShop($shop, fn () => app(ClinicBooking::class)->closedDays($shop));

    expect(closedDays())->toBe([])
        ->and($text)->toContain('2026-12-17')->toContain('part of the day: 13:00-15:00')->toContain('Staff meeting');
});

it('lets a day be closed that already has a part-day closure', function () {
    [$owner, $shop] = bookingClinic();
    $this->actingAs($owner)->post(route('time-off.store'), ['doctor_id' => null, 'reason' => 'training', 'from_date' => '2026-12-17', 'to_date' => '2026-12-17', 'from_time' => '13:00', 'to_time' => '15:00']);

    closeDay('2026-12-17');

    expect(collect(closedDays())->pluck('date')->all())->toBe(['2026-12-17']);
});

it('counts visits on the clinic’s clock, also late at night and just after midnight', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    clinicVisit($doctor, '2026-12-17 00:10');
    clinicVisit($doctor, '2026-12-17 23:40');
    clinicVisit($doctor, '2026-12-18 00:05');
    clinicVisit($doctor, '2026-12-16 23:55');
    $this->actingAs($owner);

    $visits = $this->getJson(route('closed-days.index'))->json('visits');

    expect($visits['2026-12-17'])->toBe(2)->and($visits['2026-12-18'])->toBe(1)->and($visits['2026-12-16'])->toBe(1);
});

it('closes exactly the clinic’s day, whatever the server’s clock says', function () {
    [$owner, $shop] = bookingClinic();
    $this->actingAs($owner);
    closeDay('2026-12-20');

    $off = inShop($shop, fn () => TimeOff::query()->firstOrFail());

    expect($off->starts_at->setTimezone('Asia/Tbilisi')->format('Y-m-d H:i'))->toBe('2026-12-20 00:00')
        ->and($off->ends_at->setTimezone('Asia/Tbilisi')->format('Y-m-d H:i'))->toBe('2026-12-21 00:00');
});

it('flags the visits left on a closed day, sends the person to sort them out, and unflags them when the day opens again', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop);
    $doctor = clinicDoctor($shop, [$service]);
    $visit = clinicVisit($doctor, '2026-12-17 11:00', 30, ['service_id' => $service->id]);
    $this->actingAs($owner);

    $this->post(route('closed-days.store'), ['date' => '2026-12-17'])->assertRedirect(route('calendar.index', ['reassign' => 'all']));
    expect(inShop($shop, fn () => Appointment::findOrFail($visit->id)->attention?->value))->toBe('clinic_closed');

    $id = collect(closedDays())->first()['id'];
    $this->delete(route('time-off.destroy', $id));
    expect(inShop($shop, fn () => Appointment::findOrFail($visit->id)->attention))->toBeNull();
});

it('does not touch a visit on another day, nor a cancelled one', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [$service = clinicService($shop)]);
    $other = clinicVisit($doctor, '2026-12-18 11:00', 30, ['service_id' => $service->id]);
    $cancelled = clinicVisit($doctor, '2026-12-17 12:00', 30, ['service_id' => $service->id, 'status' => 'cancelled']);
    $this->actingAs($owner);

    $this->post(route('closed-days.store'), ['date' => '2026-12-17'])->assertRedirect()->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Appointment::findOrFail($other->id)->attention))->toBeNull()
        ->and(inShop($shop, fn () => Appointment::findOrFail($cancelled->id)->attention))->toBeNull();
});

it('closes the public booking page for that day: no free times, no booking, and the days list shows none', function () {
    [$shop, $service] = publicClinic();
    $owner = User::factory()->owner($shop)->create();
    $this->actingAs($owner)->post(route('closed-days.store'), ['date' => '2026-12-17'])->assertSessionHasNoErrors();
    auth()->logout();

    $this->getJson('/book/smile/availability?service_id='.$service->id.'&from=2026-12-16&to=2026-12-18')->assertOk()
        ->assertJsonPath('days.2026-12-17', 0)->assertJsonPath('days.2026-12-16', 16);
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['date' => '2026-12-17', 'idempotency_key' => Str::uuid()->toString()]))->assertStatus(409);
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['date' => '2026-12-16', 'idempotency_key' => Str::uuid()->toString()]))->assertSuccessful();
});

it('rejects a day that is not a real date, a missing day, junk, and an over-long note', function () {
    [$owner] = bookingClinic();
    $this->actingAs($owner);

    foreach (['2026-02-30', '2026-13-01', 'tomorrow', '', '15/12/2026', '2026-12-1'] as $bad) {
        $this->post(route('closed-days.store'), ['date' => $bad])->assertSessionHasErrors('date');
    }

    $this->post(route('closed-days.store'), ['date' => '2026-12-20', 'note' => str_repeat('x', 201)])->assertSessionHasErrors('note');
    $this->post(route('closed-days.store'), ['date' => '2026-12-20', 'reason' => 'nonsense'])->assertSessionHasErrors('reason');
    $this->post(route('closed-days.store'), ['date' => ['2026-12-20']])->assertSessionHasErrors('date');
    expect(closedDays())->toBe([]);
});

it('defaults the reason to a holiday and keeps a note with markup as plain text', function () {
    [$owner] = bookingClinic();
    $this->actingAs($owner);
    closeDay('2026-12-22', ['note' => '<script>alert(1)</script> Rest day']);

    $day = closedDays()[0];

    expect($day['reason'])->toBe('holiday')->and($day['note'])->toBe('<script>alert(1)</script> Rest day');
});

it('refuses a day inside an existing longer closure, and the day just outside it is fine', function () {
    [$owner] = bookingClinic();
    $this->actingAs($owner)->post(route('time-off.store'), ['doctor_id' => null, 'reason' => 'vacation', 'from_date' => '2026-12-21', 'to_date' => '2026-12-23']);

    $this->post(route('closed-days.store'), ['date' => '2026-12-22'])->assertSessionHasErrors('date');
    $this->post(route('closed-days.store'), ['date' => '2026-12-21'])->assertSessionHasErrors('date');
    $this->post(route('closed-days.store'), ['date' => '2026-12-23'])->assertSessionHasErrors('date');
    $this->post(route('closed-days.store'), ['date' => '2026-12-24'])->assertSessionHasNoErrors();
    $this->post(route('closed-days.store'), ['date' => '2026-12-20'])->assertSessionHasNoErrors();
});

it('keeps one closure per day, however many times it is sent', function () {
    [$owner, $shop] = bookingClinic();
    $this->actingAs($owner);

    foreach (range(1, 4) as $unused) {
        closeDay('2026-12-19');
    }

    expect(inShop($shop, fn () => TimeOff::query()->whereNull('doctor_id')->count()))->toBe(1);
});

it('turns to the new year with the clinic’s clock: the old year is no longer open to change, the new one is', function () {
    [$owner, $shop] = bookingClinic();
    $this->actingAs($owner);
    // 02:30 on 1 January in Tbilisi, still 31 December on the server's clock.
    $this->travelTo(CarbonImmutable::parse('2027-01-01 02:30', 'Asia/Tbilisi'));

    $this->post(route('closed-days.store'), ['date' => '2026-12-31'])->assertSessionHasErrors('date');
    $this->post(route('closed-days.store'), ['date' => '2027-01-07'])->assertSessionHasNoErrors();
    $this->post(route('closed-days.store'), ['date' => '2028-01-07'])->assertSessionHasErrors('date');

    $this->getJson(route('closed-days.index'))->assertJsonPath('year', 2027)->assertJsonPath('days.0.date', '2027-01-07');
});

it('can close the very last day of the year, which ends at the start of the next', function () {
    [$owner] = bookingClinic();
    $this->actingAs($owner);
    closeDay('2026-12-31');

    expect(collect(closedDays())->pluck('date')->all())->toBe(['2026-12-31']);
});

it('keeps each clinic’s closed days to itself', function () {
    [$owner] = bookingClinic();
    $this->actingAs($owner);
    closeDay('2026-12-24');
    [$other] = bookingClinic();

    $this->actingAs($other)->getJson(route('closed-days.index'))->assertJsonPath('days', []);
    $id = TimeOff::withoutGlobalScopes()->value('id');
    $this->delete(route('time-off.destroy', $id))->assertNotFound();
});

it('keeps a doctor away from the whole feature', function () {
    [, $shop] = bookingClinic();
    $this->actingAs(doctorUser(clinicDoctor($shop, [])));

    $this->getJson(route('closed-days.index'))->assertForbidden();
    $this->post(route('closed-days.store'), ['date' => '2026-12-24'])->assertForbidden();
});

it('keeps visitors out of it', function () {
    $this->getJson(route('closed-days.index'))->assertUnauthorized();
    $this->post(route('closed-days.store'), ['date' => '2026-12-24'])->assertRedirect(route('login'));
});

it('lists past closed days of the year too, so they can be seen, and leaves them out of what the assistant is told', function () {
    [$owner, $shop] = bookingClinic();
    $this->actingAs($owner);
    TimeOff::withoutGlobalScopes()->create(['shop_id' => $shop->id, 'doctor_id' => null, 'reason' => 'holiday', 'starts_at' => CarbonImmutable::parse('2026-12-05', 'Asia/Tbilisi'), 'ends_at' => CarbonImmutable::parse('2026-12-06', 'Asia/Tbilisi')]);

    expect(collect(closedDays())->pluck('date')->all())->toBe(['2026-12-05'])
        ->and(inShop($shop, fn () => app(ClinicBooking::class)->closedDays($shop)))->toBe('');
});

it('tells the assistant the rest of a closure that has already begun, from today', function () {
    [$owner, $shop] = bookingClinic();
    $this->actingAs($owner);
    TimeOff::withoutGlobalScopes()->create(['shop_id' => $shop->id, 'doctor_id' => null, 'reason' => 'holiday', 'starts_at' => CarbonImmutable::parse('2026-12-12', 'Asia/Tbilisi'), 'ends_at' => CarbonImmutable::parse('2026-12-17', 'Asia/Tbilisi')]);

    expect(inShop($shop, fn () => app(ClinicBooking::class)->closedDays($shop)))->toContain('2026-12-14 to 2026-12-16');
});

it('keeps one time off however many times the same one is sent', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    $this->actingAs($owner);
    $off = ['doctor_id' => $doctor->id, 'reason' => 'vacation', 'from_date' => '2026-12-21', 'to_date' => '2026-12-22'];

    foreach (range(1, 3) as $unused) {
        $this->post(route('time-off.store'), $off)->assertSessionHasNoErrors();
    }

    expect(inShop($shop, fn () => TimeOff::query()->where('doctor_id', $doctor->id)->count()))->toBe(1);
});

it('does not let a patient move a visit onto a closed day, nor to a time the page does not offer', function () {
    [$shop, $service, $doctor] = publicClinic();
    $owner = User::factory()->owner($shop)->create();
    $visit = clinicVisit($doctor, '2026-12-16 11:00', 30, ['service_id' => $service->id]);
    $this->actingAs($owner)->post(route('closed-days.store'), ['date' => '2026-12-17'])->assertSessionHasNoErrors();

    $move = fn (string $at) => inShop($shop, fn () => app(AppointmentService::class)->move(Appointment::findOrFail($visit->id), ['starts_at' => CarbonImmutable::parse($at, 'Asia/Tbilisi')], BookingAudience::Patient));

    expect(fn () => $move('2026-12-17 11:00'))->toThrow(BookingRefused::class, 'closed')
        ->and(fn () => $move('2026-12-18 11:07'))->toThrow(BookingRefused::class)
        ->and($move('2026-12-18 11:00')->starts_at->setTimezone('Asia/Tbilisi')->format('Y-m-d H:i'))->toBe('2026-12-18 11:00');
});
