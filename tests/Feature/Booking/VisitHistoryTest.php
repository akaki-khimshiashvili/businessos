<?php

use App\Enums\AppointmentKind;
use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\ChatConversation;
use App\Models\Doctor;
use App\Models\Service;
use App\Models\Shop;
use App\Models\VisitTotal;
use App\Services\Assistant\ChatConsentGate;
use App\Services\Assistant\ClinicBooking;
use App\Services\Booking\BookingStats;
use App\Services\Money\BookingFinanceReport;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

/*
| After midnight the visits nobody marked become "done" and stay in the calendar; a month later they are deleted and
| only each day's numbers are kept. For clinics and every other business with appointments.
*/

function visitStatus(Appointment $visit): AppointmentStatus
{
    return Appointment::withoutGlobalScopes()->findOrFail($visit->id)->status;
}

function moneyOf(Shop $shop, string $range = 'month', int $offset = 0, ?Doctor $doctor = null): array
{
    return inShop($shop, fn (): array => app(BookingFinanceReport::class)->build($shop->refresh(), $range, $offset, CarbonImmutable::now(), $doctor, false, null));
}

it('marks unmarked visits as done once their day is over, and leaves the others alone', function (string $type) {
    [, $shop] = bookingClinic();
    $shop->update(['business_type' => $type]);
    $doctor = clinicDoctor($shop);
    $open = array_map(fn (AppointmentStatus $status, int $hour): Appointment => clinicVisit($doctor, "2026-12-15 {$hour}:00", 30, ['status' => $status]), [AppointmentStatus::Pending, AppointmentStatus::Confirmed, AppointmentStatus::Arrived], [10, 11, 12]);
    $missed = clinicVisit($doctor, '2026-12-15 13:00', 30, ['status' => AppointmentStatus::NoShow]);
    $cancelled = clinicVisit($doctor, '2026-12-15 14:00', 30, ['status' => AppointmentStatus::Cancelled]);
    $code = clinicVisit($doctor, '2026-12-15 15:00', 30, ['status' => AppointmentStatus::Pending, 'verification_expires_at' => '2026-12-15 15:10:00']);
    $tomorrow = clinicVisit($doctor, '2026-12-16 10:00');

    $this->travelTo(CarbonImmutable::parse('2026-12-15 23:59', 'Asia/Tbilisi'));
    $this->artisan('visits:finish-days')->assertSuccessful();
    expect(array_map(visitStatus(...), $open))->toBe([AppointmentStatus::Pending, AppointmentStatus::Confirmed, AppointmentStatus::Arrived]);

    $this->travelTo(CarbonImmutable::parse('2026-12-16 00:05', 'Asia/Tbilisi'));
    $this->artisan('visits:finish-days')->assertSuccessful();

    expect(array_unique(array_map(visitStatus(...), $open), SORT_REGULAR))->toBe([AppointmentStatus::Completed])
        ->and(visitStatus($missed))->toBe(AppointmentStatus::NoShow)
        ->and(visitStatus($cancelled))->toBe(AppointmentStatus::Cancelled)
        ->and(visitStatus($code))->toBe(AppointmentStatus::Pending)
        ->and(visitStatus($tomorrow))->toBe(AppointmentStatus::Confirmed);
})->with(['clinic', 'appointments']);

it('waits for midnight at the business, not on the server', function () {
    [, $shop] = bookingClinic();
    $shop->update(['timezone' => 'Europe/Berlin']);
    $visit = clinicVisit(clinicDoctor($shop), '2026-12-15 20:00');

    $this->travelTo(CarbonImmutable::parse('2026-12-16 00:30', 'Asia/Tbilisi'));
    $this->artisan('visits:finish-days');
    expect(visitStatus($visit))->toBe(AppointmentStatus::Confirmed);

    $this->travelTo(CarbonImmutable::parse('2026-12-16 00:15', 'Europe/Berlin'));
    $this->artisan('visits:finish-days');
    expect(visitStatus($visit))->toBe(AppointmentStatus::Completed);
});

it('keeps a finished day in the calendar and lets a wrong mark be corrected', function () {
    [$owner, $shop] = bookingClinic();
    $visit = clinicVisit(clinicDoctor($shop), '2026-12-14 10:00');
    $this->travelTo(CarbonImmutable::parse('2026-12-15 09:00', 'Asia/Tbilisi'));
    $this->artisan('visits:finish-days');

    $this->actingAs($owner)->get(route('calendar.index', ['date' => '2026-12-14']))
        ->assertInertia(fn (Assert $page) => $page->has('appointments', 1)->where('appointments.0.status', 'completed'));
    $this->actingAs($owner)->patch(route('appointments.status', $visit->id), ['status' => 'no_show'])->assertSessionHasNoErrors();

    expect(visitStatus($visit))->toBe(AppointmentStatus::NoShow);
});

it('deletes visits a month after they took place and keeps the income and the statistics', function () {
    [, $shop] = bookingClinic();
    $anna = clinicDoctor($shop, [], ['name' => 'Anna']);
    $beka = clinicDoctor($shop, [], ['name' => 'Beka']);
    $made = ['created_at' => '2026-12-02 09:00:00', 'source' => AppointmentSource::Assistant];
    clinicVisit($anna, '2026-12-03 10:00', 30, ['status' => 'completed', 'price' => 5000, 'service_name' => 'Check-up', ...$made]);
    clinicVisit($anna, '2026-12-03 11:00', 30, ['status' => 'completed', 'price' => null, 'service_name' => 'Check-up', ...$made]);
    clinicVisit($beka, '2026-12-04 10:00', 30, ['status' => 'no_show', 'price' => 3000, 'service_name' => 'Whitening', ...$made]);
    clinicVisit($beka, '2026-12-04 11:00', 30, ['status' => 'cancelled', 'price' => 3000, ...$made]);
    clinicVisit($beka, '2026-12-04 12:00', 30, ['status' => 'confirmed', 'price' => 2000, 'service_name' => 'Whitening', ...$made]);
    clinicVisit($anna, '2026-12-28 10:00', 30, ['status' => 'completed', 'price' => 7000, 'service_name' => 'Check-up', ...$made]);
    $this->travelTo(CarbonImmutable::parse('2027-01-10 12:00', 'Asia/Tbilisi'));
    $this->artisan('visits:finish-days');
    $before = [moneyOf($shop, offset: 1), moneyOf($shop, offset: 1, doctor: $beka), moneyOf($shop, 'year', 1), inShop($shop, fn (): array => app(BookingStats::class)->for($shop))];

    $this->artisan('visits:delete-old')->assertSuccessful();
    $this->artisan('visits:delete-old')->assertSuccessful();

    $left = Appointment::withoutGlobalScopes()->where('shop_id', $shop->id)->pluck('starts_at');
    $after = [moneyOf($shop, offset: 1), moneyOf($shop, offset: 1, doctor: $beka), moneyOf($shop, 'year', 1), inShop($shop, fn (): array => app(BookingStats::class)->for($shop))];

    foreach ([0, 1, 2] as $report) {
        foreach (['summary', 'series', 'services', 'doctors'] as $part) {
            expect($after[$report][$part])->toBe($before[$report][$part]);
        }
    }

    expect($left)->toHaveCount(1)
        ->and($before[0]['summary']['income'])->toBe(14000)
        ->and($after[3])->toBe($before[3])->and($after[3]['monthBefore'])->toBe(6)
        ->and(json_encode(VisitTotal::withoutGlobalScopes()->get()))->not->toContain('patient');
});

it('deletes nothing younger than a month, and never another business’s', function () {
    [, $shop] = bookingClinic();
    $recent = clinicVisit(clinicDoctor($shop), '2026-12-14 10:00');

    $this->travelTo(CarbonImmutable::parse('2027-01-13 12:00', 'Asia/Tbilisi'));
    $this->artisan('visits:delete-old');
    expect(Appointment::withoutGlobalScopes()->find($recent->id))->not->toBeNull();

    $this->travelTo(CarbonImmutable::parse('2027-01-15 12:00', 'Asia/Tbilisi'));
    $this->artisan('visits:delete-old');
    expect(Appointment::withoutGlobalScopes()->find($recent->id))->toBeNull()
        ->and(VisitTotal::withoutGlobalScopes()->where('shop_id', '!=', $shop->id)->exists())->toBeFalse();
});

it('books in the chat, finishes the day and cleans up a month later, for every kind of business', function (AppointmentKind $kind) {
    [$owner, $shop] = bookingClinic(['max_upcoming_per_patient' => 1]);
    $shop->update(['business_type' => 'appointments', 'settings' => [...$shop->settings, 'appointment_kind' => $kind->value]]);
    $services = array_map(fn (array $one): Service => clinicService($shop, $one['duration'], ['name' => $one['name'], 'price' => $one['price'] * 100]), $kind->exampleServices());
    clinicDoctor($shop, $services, ['name' => 'Nika']);

    foreach ($services as $index => $service) {
        $phone = '59911223'.$index;
        $day = CarbonImmutable::now()->addDays($index + 1);
        $chat = inShop($shop, fn (): ChatConversation => ChatConversation::factory()->create(['shop_id' => $shop->id, 'messages' => [['author' => 'Ana', 'fromShop' => false, 'text' => "{$service->name} {$day->format('l')} 10:00, Ana Lee {$phone}", 'time' => null]]]));
        $book = ['type' => 'book', 'service' => $service->name, 'date' => $day->toDateString(), 'time' => '10:00', 'name' => 'Ana Lee', 'phone' => $phone, 'visit' => 0];
        $reply = inShop($shop, fn (): string => app(ClinicBooking::class)->perform($book, $chat, $shop, 'en')['reply']);

        expect($reply)->toContain('You are booked')->toContain($service->name);
    }

    expect(app(ChatConsentGate::class)->appliesTo($shop->refresh()))->toBeFalse();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 00:05', 'Asia/Tbilisi'));
    $this->artisan('visits:finish-days');
    $visits = Appointment::withoutGlobalScopes()->where('shop_id', $shop->id)->get();
    $this->actingAs($owner)->get(route('calendar.index', ['date' => '2026-12-15']))->assertInertia(fn (Assert $page) => $page->where('appointments.0.status', 'completed'));

    expect($visits)->toHaveCount(count($services))->and($visits->pluck('status')->unique()->all())->toBe([AppointmentStatus::Completed]);

    $this->travelTo(CarbonImmutable::parse('2027-01-25 12:00', 'Asia/Tbilisi'));
    $this->artisan('visits:delete-old');

    expect(Appointment::withoutGlobalScopes()->where('shop_id', $shop->id)->exists())->toBeFalse()
        ->and((int) VisitTotal::withoutGlobalScopes()->where('shop_id', $shop->id)->where('basis', VisitTotal::VISIT)->sum('income'))->toBe(array_sum(array_column($kind->exampleServices(), 'price')) * 100);
})->with(AppointmentKind::cases());
