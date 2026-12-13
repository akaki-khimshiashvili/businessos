<?php

use App\Enums\AppointmentStatus;
use App\Enums\BookingAudience;
use App\Models\Doctor;
use App\Models\Service;
use App\Models\Shop;
use App\Models\TimeOff;
use App\Services\Booking\ClinicSchedule;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\Slot;
use App\Services\Booking\SlotFinder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Free start times as "HH:MM" on the clinic's clock.
 *
 * @return list<string>
 */
function freeTimes(Shop $shop, Service $service, Doctor $doctor, string $date = '2026-12-15', BookingAudience $audience = BookingAudience::Staff): array
{
    return inShop($shop, fn (): array => app(SlotFinder::class)->find($shop->refresh(), $service, $date, $date, $doctor, $audience)
        ->map(fn (Slot $slot): string => ClinicTime::local($shop, $slot->start)->format('H:i'))->all());
}

it('offers times on the step grid from each shift, so breaks stay free', function () {
    [, $shop] = bookingClinic(['slot_step_minutes' => 30]);
    $service = clinicService($shop, 60);
    $doctor = clinicDoctor($shop, [$service]);
    inShop($shop, fn () => $doctor->hours()->createMany([
        ['weekday' => 2, 'starts_at' => '10:15', 'ends_at' => '12:15'],
        ['weekday' => 2, 'starts_at' => '14:00', 'ends_at' => '15:00'],
    ]));

    expect(freeTimes($shop, $service, $doctor))->toBe(['10:15', '10:45', '11:15', '14:00'])
        // Weekly hours of their own: a day without rows is a day off, whatever the clinic's hours.
        ->and(freeTimes($shop, $service, $doctor, '2026-12-16'))->toBe([]);
});

it('follows the clinic’s hours for a doctor without their own, and lets a date replace them', function () {
    [, $shop] = bookingClinic(['slot_step_minutes' => 60]);
    $service = clinicService($shop, 60);
    $doctor = clinicDoctor($shop, [$service]);

    expect(freeTimes($shop, $service, $doctor))->toHaveCount(8)
        ->and(freeTimes($shop, $service, $doctor, '2026-12-20'))->toBe([]);

    inShop($shop, fn () => $doctor->dateHours()->create(['date' => '2026-12-20', 'starts_at' => '12:00', 'ends_at' => '14:00']));

    expect(freeTimes($shop, $service, $doctor, '2026-12-20'))->toBe(['12:00', '13:00']);
});

it('starts right after a visit ends, keeps the buffer and lets only the buffer run past closing', function () {
    [, $shop] = bookingClinic(['slot_step_minutes' => 60, 'buffer_minutes' => 10]);
    $service = clinicService($shop, 60);
    $doctor = clinicDoctor($shop, [$service]);
    clinicVisit($doctor, '2026-12-15 12:00', 35);

    $times = freeTimes($shop, $service, $doctor);

    // 11:00–12:00 would have no buffer before the 12:00 visit; 12:45 is its end plus the buffer.
    expect($times)->toContain('10:00', '12:45', '13:00', '17:00')
        ->not->toContain('11:00', '12:00');
});

it('frees the time of cancelled and missed visits', function () {
    [, $shop] = bookingClinic(['slot_step_minutes' => 60]);
    $service = clinicService($shop, 60);
    $doctor = clinicDoctor($shop, [$service]);
    clinicVisit($doctor, '2026-12-15 10:00', 60, ['status' => AppointmentStatus::Cancelled]);
    clinicVisit($doctor, '2026-12-15 11:00', 60, ['status' => AppointmentStatus::NoShow]);
    clinicVisit($doctor, '2026-12-15 12:00', 60, ['status' => AppointmentStatus::Pending]);

    expect(freeTimes($shop, $service, $doctor))->toContain('10:00', '11:00')->not->toContain('12:00');
});

it('takes out time off of the doctor and of the whole clinic, and a full day', function () {
    [, $shop] = bookingClinic(['slot_step_minutes' => 60]);
    $service = clinicService($shop, 60);
    $doctor = clinicDoctor($shop, [$service], ['daily_limit' => 1]);
    inShop($shop, fn () => TimeOff::factory()->create([
        'shop_id' => $shop->id, 'doctor_id' => $doctor->id,
        'starts_at' => ClinicTime::at($shop, '2026-12-15', '10:00'), 'ends_at' => ClinicTime::at($shop, '2026-12-15', '17:00'),
    ]));
    inShop($shop, fn () => TimeOff::factory()->create([
        'shop_id' => $shop->id, 'starts_at' => ClinicTime::at($shop, '2026-12-16'), 'ends_at' => ClinicTime::at($shop, '2026-12-17'),
    ]));
    clinicVisit($doctor, '2026-12-17 10:00', 60);

    expect(freeTimes($shop, $service, $doctor))->toBe(['17:00'])
        ->and(freeTimes($shop, $service, $doctor, '2026-12-16'))->toBe([])
        ->and(freeTimes($shop, $service, $doctor, '2026-12-17'))->toBe([]);
});

it('holds patients to the rules but not the team', function () {
    [, $shop] = bookingClinic(['slot_step_minutes' => 60, 'days_ahead' => 3, 'min_notice_minutes' => 180]);
    $service = clinicService($shop, 60);
    $doctor = clinicDoctor($shop, [$service]);
    $staffOnly = clinicDoctor($shop, [$service], ['accepts_bookings' => false]);
    $patient = BookingAudience::Patient;

    // 08:00 now: at least three hours ahead is 11:00; "3 days" is today plus three.
    expect(freeTimes($shop, $service, $doctor, '2026-12-14', $patient)[0])->toBe('11:00')
        ->and(freeTimes($shop, $service, $doctor, '2026-12-14')[0])->toBe('10:00')
        ->and(freeTimes($shop, $service, $doctor, '2026-12-17', $patient))->not->toBe([])
        ->and(freeTimes($shop, $service, $doctor, '2026-12-18', $patient))->toBe([])
        ->and(freeTimes($shop, $service, $doctor, '2026-12-18'))->not->toBe([])
        ->and(freeTimes($shop, $service, $staffOnly, '2026-12-15', $patient))->toBe([])
        ->and(freeTimes($shop, $service, $staffOnly))->not->toBe([]);

    $shop->update(['settings' => ['booking' => [...$shop->settings['booking'], 'enabled' => false]]]);

    expect(freeTimes($shop, $service, $doctor, '2026-12-15', $patient))->toBe([])
        ->and(freeTimes($shop, $service, $doctor))->not->toBe([]);
});

it('offers only doctors who do the service, for as long as it takes them', function () {
    [, $shop] = bookingClinic(['slot_step_minutes' => 60]);
    $service = clinicService($shop, 60);
    $slow = clinicDoctor($shop, []);
    $other = clinicDoctor($shop, []);
    inShop($shop, fn () => $slow->services()->attach($service->id, ['duration_minutes' => 240]));

    expect(freeTimes($shop, $service, $slow))->toHaveCount(5)
        ->and(freeTimes($shop, $service, $other))->toBe([]);
});

it('reads working hours on the clinic’s own clock', function () {
    [, $shop] = bookingClinic();
    $shop->update(['timezone' => 'Europe/London']);
    $service = clinicService($shop, 60);
    $doctor = clinicDoctor($shop, [$service]);

    $first = inShop($shop, fn () => app(SlotFinder::class)->find($shop, $service, '2026-12-15', '2026-12-15', $doctor)->first());

    expect($first->start->utc()->format('H:i'))->toBe('10:00')
        ->and($first->start->timezoneName)->toBe(config('app.timezone'));
});

it('ranks the best times: earliest day, no gaps, then the least busy doctor', function () {
    [, $shop] = bookingClinic(['slot_step_minutes' => 60]);
    $service = clinicService($shop, 60);
    $busy = clinicDoctor($shop, [$service], ['position' => 1]);
    $idle = clinicDoctor($shop, [$service], ['position' => 2]);
    clinicVisit($busy, '2026-12-15 12:00', 60);

    $best = inShop($shop, fn () => app(SlotFinder::class)->best(ClinicSchedule::load($shop, '2026-12-15', '2026-12-16'), $service, '2026-12-15', '2026-12-16', BookingAudience::Staff, 3));

    expect(array_map(fn (Slot $slot): array => [$slot->doctorId, ClinicTime::local($shop, $slot->start)->format('d H:i'), $slot->touching], $best))->toBe([
        [$idle->id, '15 10:00', true],
        [$idle->id, '15 17:00', true],
        [$busy->id, '15 11:00', true],
    ]);
});

it('reads a month of free times with a fixed number of queries', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 60);
    foreach (range(1, 5) as $i) {
        clinicVisit(clinicDoctor($shop, [$service]), "2026-12-1{$i} 11:00");
    }
    DB::enableQueryLog();

    inShop($shop, fn () => app(SlotFinder::class)->find($shop, $service, '2026-12-14', CarbonImmutable::parse('2026-12-14')->addDays(30)->toDateString()));

    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(7);
});
