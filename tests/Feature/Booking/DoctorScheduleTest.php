<?php

use App\Enums\AppointmentStatus;
use App\Enums\AttentionReason;
use App\Enums\BookingAudience;
use App\Models\Doctor;
use App\Models\Service;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\AppointmentNotification;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\Slot;
use App\Services\Booking\SlotFinder;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Free start times of the doctor on the clinic's clock (the date is a Tuesday the clinic is open).
 *
 * @return list<string>
 */
function doctorTimes(Shop $shop, Service $service, Doctor $doctor, string $date = '2026-12-15', BookingAudience $audience = BookingAudience::Staff): array
{
    return inShop($shop, fn (): array => app(SlotFinder::class)->find($shop->refresh(), $service, $date, $date, $doctor->fresh(), $audience)
        ->map(fn (Slot $slot): string => ClinicTime::local($shop, $slot->start)->format('H:i'))->all());
}

/**
 * @param  list<array{weekday: int, start: string, end: string}>  $hours
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function scheduleBody(array $hours, bool $clinicHours = false, array $extra = []): array
{
    return ['uses_clinic_hours' => $clinicHours, 'hours' => $hours, ...$extra];
}

function tuesday(string $start, string $end): array
{
    return ['weekday' => 2, 'start' => $start, 'end' => $end];
}

// --- Who may change a schedule ---

it('lets a doctor change only their own schedule, the owner anyone’s, and nobody else', function () {
    [$owner, $shop] = bookingClinic();
    [$me, $colleague] = [clinicDoctor($shop, []), clinicDoctor($shop, [])];
    $doctorLogin = doctorUser($me);
    $reception = staffWith($shop, ['manage_doctors' => false]);
    $body = scheduleBody([tuesday('09:00', '13:00')]);
    [, $otherShop] = bookingClinic();
    $stranger = User::factory()->owner($otherShop)->create();

    $this->actingAs($doctorLogin);
    $this->put(route('doctors.schedule', $me), $body)->assertSessionHasNoErrors();
    $this->put(route('doctors.schedule', $colleague), $body)->assertForbidden();
    $this->post(route('doctors.exceptions.store', $colleague), ['date' => '2026-12-22', 'ranges' => []])->assertForbidden();
    $this->put(route('doctors.hours', $colleague), ['hours' => []])->assertForbidden();
    $this->post(route('time-off.store'), ['doctor_id' => $me->id, 'reason' => 'vacation', 'from_date' => '2026-12-20', 'to_date' => '2026-12-20'])->assertSessionHasNoErrors();
    $this->post(route('time-off.store'), ['doctor_id' => $colleague->id, 'reason' => 'vacation', 'from_date' => '2026-12-20', 'to_date' => '2026-12-20'])->assertForbidden();

    $this->actingAs($owner)->put(route('doctors.schedule', $colleague), $body)->assertSessionHasNoErrors();
    $this->actingAs($reception)->put(route('doctors.schedule', $me), $body)->assertForbidden();
    $this->actingAs($stranger)->put(route('doctors.schedule', $me), $body)->assertNotFound();

    expect(inShop($shop, fn () => $me->fresh()->uses_clinic_hours))->toBeFalse();
});

it('keeps a doctor away from what is not theirs: services, active flag, login and clinic rules', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop);
    $me = clinicDoctor($shop, [$service]);
    $this->actingAs(doctorUser($me));

    $this->put(route('doctors.update', $me), ['name' => 'Renamed', 'color' => 'blue', 'services' => []])->assertForbidden();
    $this->patch(route('doctors.active', $me), ['is_active' => false])->assertForbidden();
    $this->post(route('doctors.login.invite', $me), ['email' => 'x@example.com'])->assertForbidden();
    $this->delete(route('doctors.login.unlink', $me))->assertForbidden();
    $this->put(route('booking.settings.update'), ['days_ahead' => 90])->assertForbidden();
    $this->get(route('doctors.index'))->assertForbidden();
    $this->put(route('doctors.schedule', $me), scheduleBody([], true, ['name' => 'Renamed', 'is_active' => false, 'position' => 9, 'user_id' => null]))->assertSessionHasNoErrors();

    $fresh = inShop($shop, fn () => $me->fresh()->load('services'));
    expect($fresh->name)->not->toBe('Renamed')->and($fresh->is_active)->toBeTrue()->and($fresh->user_id)->not->toBeNull()->and($fresh->services)->toHaveCount(1);
});

it('opens My schedule for a doctor, and for an owner who treats, and sends other owners to the list', function () {
    [$owner, $shop] = bookingClinic();
    $me = clinicDoctor($shop, []);
    $login = doctorUser($me);

    $this->actingAs($login)->get(route('my-schedule'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Calendar/MySchedule')
        ->where('doctor.id', $me->id)->where('doctor.usesClinicHours', true)->has('clinic.hours', 6)->where('doctors', []));

    $this->actingAs($owner)->get(route('my-schedule'))->assertRedirect(route('doctors.index'));
    $this->get(route('my-schedule', ['doctor' => $me->id]))->assertOk()->assertInertia(fn (Assert $page) => $page->where('doctor.id', $me->id)->has('doctors', 1));

    $this->post(route('doctors.me'));
    $this->get(route('my-schedule'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('doctor.isMe', true));

    $this->actingAs(staffWith($shop, ['manage_doctors' => false]))->get(route('my-schedule', ['doctor' => $me->id]))->assertForbidden();
});

// --- Hours: falling back to the clinic, and closed days ---

it('uses the clinic’s hours until the doctor saves their own, and an empty own schedule means closed', function () {
    [, $shop] = bookingClinic(['slot_step_minutes' => 60]);
    $service = clinicService($shop, 60);
    $doctor = clinicDoctor($shop, [$service]);
    $this->actingAs(doctorUser($doctor));

    expect(doctorTimes($shop, $service, $doctor))->toHaveCount(8);

    $this->put(route('doctors.schedule', $doctor), scheduleBody([]))->assertSessionHasNoErrors();
    expect(doctorTimes($shop, $service, $doctor))->toBe([]);

    $this->put(route('doctors.schedule', $doctor), scheduleBody([], true))->assertSessionHasNoErrors();
    expect(doctorTimes($shop, $service, $doctor))->toHaveCount(8)->and(inShop($shop, fn () => $doctor->hours()->count()))->toBe(0);
});

it('lets a doctor work two intervals a day and replaces the old rows each save', function () {
    [, $shop] = bookingClinic(['slot_step_minutes' => 60]);
    $service = clinicService($shop, 60);
    $doctor = clinicDoctor($shop, [$service]);
    $this->actingAs(doctorUser($doctor));

    $this->put(route('doctors.schedule', $doctor), scheduleBody([tuesday('09:00', '13:00'), tuesday('14:00', '18:00')]))->assertSessionHasNoErrors();
    expect(doctorTimes($shop, $service, $doctor))->toBe(['09:00', '10:00', '11:00', '12:00', '14:00', '15:00', '16:00', '17:00']);

    $this->put(route('doctors.schedule', $doctor), scheduleBody([tuesday('10:00', '12:00')]))->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $doctor->hours()->count()))->toBe(1)->and(doctorTimes($shop, $service, $doctor))->toBe(['10:00', '11:00']);
});

it('shows "using the clinic’s hours" only while the doctor really follows them', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    $this->actingAs(doctorUser($doctor));

    $this->get(route('my-schedule'))->assertInertia(fn (Assert $page) => $page->where('doctor.usesClinicHours', true));
    $this->put(route('doctors.schedule', $doctor), scheduleBody([]));
    $this->get(route('my-schedule'))->assertInertia(fn (Assert $page) => $page->where('doctor.usesClinicHours', false)->where('doctor.hours', []));
});

// --- Validation ---

it('refuses hours that are not valid', function (array $hours, string $message) {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    $this->actingAs(doctorUser($doctor));

    $this->put(route('doctors.schedule', $doctor), scheduleBody($hours))->assertSessionHasErrors('hours');
    expect(session('errors')->first('hours'))->toContain($message)
        ->and(inShop($shop, fn () => $doctor->hours()->count()))->toBe(0);
})->with([
    'end before start' => [[['weekday' => 2, 'start' => '14:00', 'end' => '10:00']], 'past midnight'],
    'overnight' => [[['weekday' => 2, 'start' => '20:00', 'end' => '02:00']], 'past midnight'],
    'ends at midnight' => [[['weekday' => 2, 'start' => '20:00', 'end' => '00:00']], 'past midnight'],
    'same time' => [[['weekday' => 2, 'start' => '10:00', 'end' => '10:00']], 'must end after it starts'],
    'bad format' => [[['weekday' => 2, 'start' => '9:00', 'end' => '12:00']], 'steps of 5 minutes'],
    'not five minutes' => [[['weekday' => 2, 'start' => '09:03', 'end' => '12:00']], 'steps of 5 minutes'],
    'overlap' => [[['weekday' => 2, 'start' => '09:00', 'end' => '13:00'], ['weekday' => 2, 'start' => '12:00', 'end' => '15:00']], 'overlap or touch'],
    'touching' => [[['weekday' => 2, 'start' => '09:00', 'end' => '13:00'], ['weekday' => 2, 'start' => '13:00', 'end' => '15:00']], 'overlap or touch'],
    'five a day' => [[['weekday' => 2, 'start' => '08:00', 'end' => '09:00'], ['weekday' => 2, 'start' => '10:00', 'end' => '11:00'], ['weekday' => 2, 'start' => '12:00', 'end' => '13:00'], ['weekday' => 2, 'start' => '14:00', 'end' => '15:00'], ['weekday' => 2, 'start' => '16:00', 'end' => '17:00']], 'at most 4'],
    'no such day' => [[['weekday' => 8, 'start' => '09:00', 'end' => '12:00']], 'must end after it starts'],
]);

it('allows the same hours on different days and four intervals on one', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    $this->actingAs(doctorUser($doctor));

    $this->put(route('doctors.schedule', $doctor), scheduleBody([
        tuesday('08:00', '09:00'), tuesday('10:00', '11:00'), tuesday('12:00', '13:00'), tuesday('14:00', '15:00'),
        ['weekday' => 3, 'start' => '08:00', 'end' => '09:00'],
    ]))->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $doctor->hours()->count()))->toBe(5);
});

it('refuses preferences out of range', function (string $field, mixed $value) {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    $this->actingAs(doctorUser($doctor));

    $this->put(route('doctors.schedule', $doctor), scheduleBody([], true, [$field => $value]))->assertSessionHasErrors($field);
})->with([
    'step not allowed' => ['slot_step_minutes', 25],
    'buffer too long' => ['buffer_minutes', 61],
    'negative buffer' => ['buffer_minutes', -1],
    'days ahead too far' => ['days_ahead', 181],
    'notice too long' => ['min_notice_minutes', 43201],
    'limit zero' => ['daily_limit', 0],
]);

it('does not block hours shorter than the shortest service, and says so on the page', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [clinicService($shop, 45)]);
    $this->actingAs(doctorUser($doctor));

    $this->put(route('doctors.schedule', $doctor), scheduleBody([tuesday('10:00', '10:30')]))->assertSessionHasNoErrors();
    $this->get(route('my-schedule'))->assertInertia(fn (Assert $page) => $page->where('shortestServiceMinutes', 45)->where('doctor.hours.0.end', '10:30'));
});

// --- Date exceptions ---

it('adds a date with other hours, replaces a duplicate date, removes it, and refuses the past', function () {
    [, $shop] = bookingClinic(['slot_step_minutes' => 60]);
    $service = clinicService($shop, 60);
    $doctor = clinicDoctor($shop, [$service]);
    $this->actingAs(doctorUser($doctor));

    $this->post(route('doctors.exceptions.store', $doctor), ['date' => '2026-12-20', 'ranges' => [['start' => '12:00', 'end' => '14:00']]])->assertSessionHasNoErrors();
    expect(doctorTimes($shop, $service, $doctor, '2026-12-20'))->toBe(['12:00', '13:00']);

    $this->post(route('doctors.exceptions.store', $doctor), ['date' => '2026-12-20', 'ranges' => [['start' => '09:00', 'end' => '10:00']]])->assertSessionHasNoErrors();
    expect(doctorTimes($shop, $service, $doctor, '2026-12-20'))->toBe(['09:00'])->and(inShop($shop, fn () => $doctor->dateHours()->count()))->toBe(1);

    $this->post(route('doctors.exceptions.store', $doctor), ['date' => '2026-12-13', 'ranges' => [['start' => '09:00', 'end' => '10:00']]])->assertSessionHasErrors('date');
    $this->post(route('doctors.exceptions.store', $doctor), ['date' => '2026-12-20', 'ranges' => [['start' => '22:00', 'end' => '06:00']]])->assertSessionHasErrors('ranges');

    $this->post(route('doctors.exceptions.store', $doctor), ['date' => '2026-12-20', 'ranges' => []])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $doctor->dateHours()->count()))->toBe(0)->and(doctorTimes($shop, $service, $doctor, '2026-12-20'))->toBe([]);
});

// --- Preferences change what SlotFinder offers ---

it('offers times on the doctor’s own interval instead of the clinic’s', function () {
    [, $shop] = bookingClinic(['slot_step_minutes' => 30]);
    $service = clinicService($shop, 30);
    $doctor = clinicDoctor($shop, [$service]);
    $this->actingAs(doctorUser($doctor));
    $this->put(route('doctors.schedule', $doctor), scheduleBody([tuesday('09:00', '11:00')], false))->assertSessionHasNoErrors();

    expect(doctorTimes($shop, $service, $doctor))->toBe(['09:00', '09:30', '10:00', '10:30']);

    $this->put(route('doctors.schedule', $doctor), scheduleBody([tuesday('09:00', '11:00')], false, ['slot_step_minutes' => 60]));
    expect(doctorTimes($shop, $service, $doctor))->toBe(['09:00', '10:00']);

    $this->put(route('doctors.schedule', $doctor), scheduleBody([tuesday('09:00', '11:00')], false, ['slot_step_minutes' => 15]));
    expect(doctorTimes($shop, $service, $doctor))->toHaveCount(7);
});

it('keeps a rest between this doctor’s visits', function () {
    [, $shop] = bookingClinic(['slot_step_minutes' => 30, 'buffer_minutes' => 0]);
    $service = clinicService($shop, 30);
    $doctor = clinicDoctor($shop, [$service], ['buffer_minutes' => 15]);
    inShop($shop, fn () => $doctor->update(['uses_clinic_hours' => false]));
    inShop($shop, fn () => $doctor->hours()->create(['weekday' => 2, 'starts_at' => '09:00', 'ends_at' => '11:00']));
    clinicVisit($doctor, '2026-12-15 09:00', 30);

    // 09:30 is taken by the 15 minute rest; the first free time is right after it.
    expect(doctorTimes($shop, $service, $doctor))->toBe(['09:45', '10:00', '10:30']);

    inShop($shop, fn () => $doctor->update(['buffer_minutes' => null]));
    expect(doctorTimes($shop, $service, $doctor))->toBe(['09:30', '10:00', '10:30']);
});

it('holds patients to the doctor’s own notice and days ahead, but never past the clinic’s', function () {
    [, $shop] = bookingClinic(['min_notice_minutes' => 60, 'days_ahead' => 14, 'slot_step_minutes' => 60]);
    $service = clinicService($shop, 60);
    // "Now" is Monday 14 December 08:00; the clinic opens at 10:00.
    $doctor = clinicDoctor($shop, [$service]);

    expect(doctorTimes($shop, $service, $doctor, '2026-12-14', BookingAudience::Patient))->toHaveCount(8);

    inShop($shop, fn () => $doctor->update(['min_notice_minutes' => 300]));
    expect(doctorTimes($shop, $service, $doctor, '2026-12-14', BookingAudience::Patient))->toBe(['13:00', '14:00', '15:00', '16:00', '17:00']);

    inShop($shop, fn () => $doctor->update(['days_ahead' => 2]));
    expect(doctorTimes($shop, $service, $doctor, '2026-12-16', BookingAudience::Patient))->toHaveCount(8)
        ->and(doctorTimes($shop, $service, $doctor, '2026-12-17', BookingAudience::Patient))->toBe([])
        // The team is not held to it.
        ->and(doctorTimes($shop, $service, $doctor, '2026-12-17', BookingAudience::Staff))->toHaveCount(8);

    // A bigger number is cut to the clinic's own 14 days: Monday the 28th is the last day.
    inShop($shop, fn () => $doctor->update(['days_ahead' => 90]));
    expect(doctorTimes($shop, $service, $doctor, '2026-12-28', BookingAudience::Patient))->toHaveCount(8)
        ->and(doctorTimes($shop, $service, $doctor, '2026-12-29', BookingAudience::Patient))->toBe([]);
});

it('stops a day at the doctor’s own daily limit', function () {
    [, $shop] = bookingClinic(['slot_step_minutes' => 60]);
    $service = clinicService($shop, 60);
    $doctor = clinicDoctor($shop, [$service]);
    $this->actingAs(doctorUser($doctor));
    clinicVisit($doctor, '2026-12-15 10:00', 60);

    expect(doctorTimes($shop, $service, $doctor))->toHaveCount(7);

    $this->put(route('doctors.schedule', $doctor), scheduleBody([], true, ['daily_limit' => 1]))->assertSessionHasNoErrors();
    expect(doctorTimes($shop, $service, $doctor))->toBe([])->and(inShop($shop, fn () => $doctor->fresh()->daily_limit))->toBe(1);
});

it('saves blank preferences as the clinic’s rule', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [], ['slot_step_minutes' => 15, 'buffer_minutes' => 10, 'days_ahead' => 5, 'min_notice_minutes' => 30, 'daily_limit' => 3]);
    $this->actingAs(doctorUser($doctor));

    $this->put(route('doctors.schedule', $doctor), scheduleBody([], true, ['slot_step_minutes' => '', 'buffer_minutes' => null, 'days_ahead' => '', 'min_notice_minutes' => '', 'daily_limit' => '']))->assertSessionHasNoErrors();

    $fresh = inShop($shop, fn () => $doctor->fresh());
    expect([$fresh->slot_step_minutes, $fresh->buffer_minutes, $fresh->days_ahead, $fresh->min_notice_minutes, $fresh->daily_limit])->toBe([null, null, null, null, null]);
});

// --- Visits that no longer fit ---

it('tells the doctor how many booked visits fall outside new hours, and saves nothing until they confirm', function () {
    Notification::fake();
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop, 30);
    $doctor = clinicDoctor($shop, [$service]);
    $kept = clinicVisit($doctor, '2026-12-15 10:00', 30, ['service_id' => $service->id]);
    $outside = [clinicVisit($doctor, '2026-12-15 16:00', 30, ['service_id' => $service->id]), clinicVisit($doctor, '2026-12-22 17:00', 30, ['service_id' => $service->id])];
    $this->actingAs(doctorUser($doctor));
    $body = scheduleBody([tuesday('09:00', '13:00')]);

    $this->put(route('doctors.schedule', $doctor), $body)->assertSessionHasErrors(['affected' => '2 booked visits fall outside these hours.']);
    expect(inShop($shop, fn () => $doctor->hours()->count()))->toBe(0)
        ->and(inShop($shop, fn () => $doctor->fresh()->uses_clinic_hours))->toBeTrue();

    $this->put(route('doctors.schedule', $doctor), [...$body, 'confirm' => true])->assertSessionHasNoErrors();

    $flag = fn ($visit) => inShop($shop, fn () => $visit->fresh()->attention);
    expect(inShop($shop, fn () => $doctor->hours()->count()))->toBe(1)
        ->and($flag($kept))->toBeNull()
        ->and($flag($outside[0]))->toBe(AttentionReason::OutsideHours)
        ->and($flag($outside[1]))->toBe(AttentionReason::OutsideHours)
        ->and(inShop($shop, fn () => $outside[0]->fresh()->status))->toBe(AppointmentStatus::Confirmed);
    Notification::assertSentTo($owner, AppointmentNotification::class);
});

it('asks for confirmation before a date exception takes a booked day away, and never moves the visit', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [clinicService($shop)]);
    $visit = clinicVisit($doctor, '2026-12-15 11:00');
    $this->actingAs(doctorUser($doctor));
    $body = ['date' => '2026-12-15', 'ranges' => [['start' => '14:00', 'end' => '16:00']]];

    $this->post(route('doctors.exceptions.store', $doctor), $body)->assertSessionHasErrors(['affected' => '1 booked visit falls outside these hours.']);
    expect(inShop($shop, fn () => $doctor->dateHours()->count()))->toBe(0);

    $this->post(route('doctors.exceptions.store', $doctor), [...$body, 'confirm' => true])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $visit->fresh()->attention))->toBe(AttentionReason::OutsideHours)
        ->and(inShop($shop, fn () => $visit->fresh()->starts_at->equalTo($visit->starts_at)))->toBeTrue();
});

it('does not ask when the visits still fit', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [clinicService($shop)]);
    clinicVisit($doctor, '2026-12-15 11:00');
    $this->actingAs(doctorUser($doctor));

    $this->put(route('doctors.schedule', $doctor), scheduleBody([tuesday('09:00', '13:00')]))->assertSessionHasNoErrors();
});

it('is not fooled by a past or cancelled visit, or one already flagged', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [clinicService($shop)]);
    clinicVisit($doctor, '2026-12-15 16:00', 30, ['status' => AppointmentStatus::Cancelled]);
    clinicVisit($doctor, '2026-12-15 17:00', 30, ['attention' => AttentionReason::DoctorOff]);
    $this->actingAs(doctorUser($doctor));

    $this->put(route('doctors.schedule', $doctor), scheduleBody([tuesday('09:00', '13:00')]))->assertSessionHasNoErrors();
});

it('refuses overlapping saves from turning into doubled rows', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    $this->actingAs(doctorUser($doctor));

    foreach (range(1, 3) as $i) {
        $this->put(route('doctors.schedule', $doctor), scheduleBody([tuesday('09:00', '12:00'), tuesday('13:00', '17:00')]))->assertSessionHasNoErrors();
    }

    expect(inShop($shop, fn () => $doctor->hours()->count()))->toBe(2);
});

it('keeps the old hours route working and in step with the new flag', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    $this->actingAs($owner);

    $this->put(route('doctors.hours', $doctor), ['hours' => [tuesday('10:00', '12:00')]]);
    expect(inShop($shop, fn () => $doctor->fresh()->uses_clinic_hours))->toBeFalse();
    $this->put(route('doctors.hours', $doctor), ['hours' => []]);
    expect(inShop($shop, fn () => $doctor->fresh()->uses_clinic_hours))->toBeTrue();
});

it('asks for confirmation on the old hours and date routes too', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [clinicService($shop)]);
    $visit = clinicVisit($doctor, '2026-12-15 16:00');
    $this->actingAs($owner);

    $this->put(route('doctors.hours', $doctor), ['hours' => [tuesday('09:00', '13:00')]])->assertSessionHasErrors('affected');
    $this->post(route('doctors.dates.store', $doctor), ['date' => '2026-12-15', 'ranges' => [['start' => '09:00', 'end' => '12:00']]])->assertSessionHasErrors('affected');
    expect(inShop($shop, fn () => $doctor->hours()->count()))->toBe(0)->and(inShop($shop, fn () => $visit->fresh()->attention))->toBeNull();

    $this->put(route('doctors.hours', $doctor), ['hours' => [tuesday('09:00', '13:00'), tuesday('13:00', '15:00')], 'confirm' => true])->assertSessionHasErrors('hours');
    $this->put(route('doctors.hours', $doctor), ['hours' => [tuesday('09:00', '13:00')], 'confirm' => true])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $visit->fresh()->attention))->toBe(AttentionReason::OutsideHours);
});

it('warns when switching off the last doctor of an offered service', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [clinicService($shop, 30, ['name' => 'Cleaning'])]);
    $this->actingAs($owner);

    $this->patch(route('doctors.active', $doctor), ['is_active' => false])->assertSessionHas('inertia.flash_data.error');
});
