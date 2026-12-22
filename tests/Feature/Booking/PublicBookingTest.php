<?php

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Shop;
use App\Models\TimeOff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return list<Appointment>
 */
function visitsAt(Shop $shop): array
{
    return inShop($shop, fn (): array => Appointment::query()->orderBy('id')->get()->all());
}

// --- Finding the clinic ---

it('answers the same 404 for an unknown address, a page that is off and a business that is not a clinic', function (string $method, string $uri) {
    publicClinic();
    Shop::factory()->clinic()->create(['booking_slug' => 'quiet', 'booking_page_enabled' => false]);
    Shop::factory()->create(['booking_slug' => 'a-shop', 'booking_page_enabled' => true]);

    foreach (['nowhere', 'quiet', 'a-shop', 'SMILE'] as $slug) {
        $this->call($method, str_replace('{slug}', $slug, $uri), ['service_id' => 1])->assertNotFound();
    }
})->with([
    'page' => ['GET', '/book/{slug}'],
    'availability' => ['GET', '/book/{slug}/availability'],
    'store' => ['POST', '/book/{slug}/appointments'],
]);

it('answers 404 for a visit link or photo of a clinic whose page is off', function () {
    [$shop] = publicClinic();
    $shop->update(['booking_page_enabled' => false]);

    $this->get('/book/smile/visit/'.str_repeat('a', 40))->assertNotFound();
    $this->get('/book/smile/doctors/1/photo')->assertNotFound();
});

it('tells patients that online booking is closed, with the clinic phone, when the clinic switched it off', function () {
    [$shop, $service] = publicClinic(['enabled' => false]);

    $this->get('/book/smile')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Book/Closed')->where('clinic.phone', '+995322000000'));
    $this->getJson('/book/smile/availability?service_id='.$service->id)->assertStatus(409)->assertJsonPath('reason', 'booking_off')
        ->assertJsonPath('message', fn (string $message) => str_contains($message, '+995322000000'));
    $this->postJson('/book/smile/appointments', bookingPayload($service))->assertStatus(409)->assertJsonPath('reason', 'booking_off');
    expect(visitsAt($shop))->toBeEmpty();
});

// --- The page ---

it('lists active services with bookable doctors, and each doctor’s own price, time and note', function () {
    [$shop, $service] = publicClinic(service: ['category' => 'Dental', 'description' => 'A full check', 'price_from' => true]);
    $other = clinicDoctor($shop, [$service], ['name' => 'Dr Nino']);
    inShop($shop, fn () => $other->services()->updateExistingPivot($service->id, ['price' => 8000, 'duration_minutes' => 45, 'note' => 'Includes X-ray']));
    $hidden = clinicService($shop, 30, ['name' => 'Hidden service']);
    clinicDoctor($shop, [$hidden], ['name' => 'Dr Hidden', 'show_on_booking_page' => false]);
    clinicService($shop, 30, ['name' => 'Nobody does this']);
    clinicService($shop, 30, ['name' => 'Switched off', 'is_active' => false]);

    $this->get('/book/smile')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Book/Show')
        ->where('clinic.name', 'Smile Clinic')
        ->where('clinic.address', 'Rustaveli 1')
        ->has('services', 1)
        ->where('services.0.name', 'Check-up')
        ->where('services.0.category', 'Dental')
        ->where('services.0.priceFrom', true)
        ->has('services.0.offers', 2)
        ->where('services.0.offers.0.price', 5000)
        ->where('services.0.offers.0.priceFrom', true)
        ->where('services.0.offers.1.price', 8000)
        ->where('services.0.offers.1.priceFrom', false)
        ->where('services.0.offers.1.durationMinutes', 45)
        ->where('services.0.offers.1.note', 'Includes X-ray')
        ->has('doctors', 2)
        ->where('doctors.0.name', 'Dr Giorgi')
        ->where('doctors.0.photoUrl', null)
        ->where('shop', null)
        ->has('formToken'));
});

it('hides doctors who are inactive or do not take bookings, and a service left with nobody', function () {
    [$shop, , $doctor] = publicClinic();
    inShop($shop, fn () => $doctor->update(['accepts_bookings' => false]));

    $this->get('/book/smile')->assertInertia(fn (Assert $page) => $page->has('services', 0)->has('doctors', 0));

    inShop($shop, fn () => $doctor->update(['accepts_bookings' => true, 'is_active' => false]));
    $this->get('/book/smile')->assertInertia(fn (Assert $page) => $page->has('services', 0));
});

it('shows nothing about patients or other clinics', function () {
    [, , $doctor] = publicClinic();
    clinicVisit($doctor, '2026-12-15 10:00', 30, ['patient_name' => 'Secret Patient', 'patient_phone' => '+995599000000']);
    [, $other] = bookingClinic();
    clinicService($other, 30, ['name' => 'Other clinic service']);

    $body = $this->get('/book/smile')->getContent();

    expect($body)->not->toContain('Secret Patient')->and($body)->not->toContain('599000000')->and($body)->not->toContain('Other clinic service');
});

// --- Free times ---

it('offers the free times of a working day on the step grid, up to the shift’s end', function () {
    [, $service] = publicClinic();

    $response = $this->getJson('/book/smile/availability?service_id='.$service->id.'&from=2026-12-15&to=2026-12-16')->assertOk();

    expect(collect($response->json('slots.2026-12-15'))->pluck('time')->first())->toBe('10:00')
        ->and(collect($response->json('slots.2026-12-15'))->pluck('time')->last())->toBe('17:30')
        ->and($response->json('days.2026-12-15'))->toBe(16)
        ->and($response->json('timezone'))->toBe('Asia/Tbilisi')
        ->and($response->json('slots.2026-12-15.0.doctorName'))->toBe('Dr Giorgi');
});

it('offers nothing on a closed day and points to the next day with free times', function () {
    [, $service] = publicClinic();

    $response = $this->getJson('/book/smile/availability?service_id='.$service->id.'&from=2026-12-20&to=2026-12-20')->assertOk();

    expect($response->json('days.2026-12-20'))->toBe(0)->and($response->json('next'))->toBe('2026-12-21');
});

it('takes taken times, the doctor’s time off and the clinic’s holidays out', function () {
    [$shop, $service, $doctor] = publicClinic();
    clinicVisit($doctor, '2026-12-15 10:00', 30);
    inShop($shop, function () use ($doctor) {
        TimeOff::factory()->create(['shop_id' => $doctor->shop_id, 'doctor_id' => $doctor->id, 'starts_at' => CarbonImmutable::parse('2026-12-16 00:00', 'Asia/Tbilisi'), 'ends_at' => CarbonImmutable::parse('2026-12-17 00:00', 'Asia/Tbilisi')]);
        TimeOff::factory()->create(['shop_id' => $doctor->shop_id, 'doctor_id' => null, 'starts_at' => CarbonImmutable::parse('2026-12-17 00:00', 'Asia/Tbilisi'), 'ends_at' => CarbonImmutable::parse('2026-12-18 00:00', 'Asia/Tbilisi')]);
    });

    $response = $this->getJson('/book/smile/availability?service_id='.$service->id.'&from=2026-12-15&to=2026-12-17');

    expect(collect($response->json('slots.2026-12-15'))->pluck('time')->all())->not->toContain('10:00')->toContain('10:30')
        ->and($response->json('days.2026-12-16'))->toBe(0)
        ->and($response->json('days.2026-12-17'))->toBe(0);
});

it('keeps the buffer, the doctor’s own step and the daily limit', function () {
    [, $service, $doctor] = publicClinic(doctor: ['buffer_minutes' => 30, 'slot_step_minutes' => 60, 'daily_limit' => 2]);

    $times = collect($this->getJson('/book/smile/availability?service_id='.$service->id.'&from=2026-12-15&to=2026-12-15')->json('slots.2026-12-15'))->pluck('time')->all();
    expect($times)->toContain('10:00')->toContain('11:00')->not->toContain('10:30');

    clinicVisit($doctor, '2026-12-15 10:00', 30);
    clinicVisit($doctor, '2026-12-15 14:00', 30);
    Cache::flush();
    $this->getJson('/book/smile/availability?service_id='.$service->id.'&from=2026-12-15&to=2026-12-15')->assertJsonPath('days.2026-12-15', 0);
});

it('keeps the minimum notice and how far ahead patients can book, the doctor’s own value first', function () {
    [, $service] = publicClinic(['min_notice_minutes' => 300, 'days_ahead' => 5], doctor: ['days_ahead' => 3]);

    $range = $this->getJson('/book/smile/availability?service_id='.$service->id.'&from=2026-12-14&to=2026-12-19')->json();

    expect(collect($range['slots']['2026-12-14'])->pluck('time')->first())->toBe('13:00')
        ->and($range['days']['2026-12-17'])->toBeGreaterThan(0)
        ->and($range['days']['2026-12-18'])->toBe(0)
        ->and($range['lastDate'])->toBe('2026-12-19');
});

it('limits a range to 31 days and never looks into the past', function () {
    [, $service] = publicClinic(['days_ahead' => 180]);

    $response = $this->getJson('/book/smile/availability?service_id='.$service->id.'&from=2026-12-01&to=2027-06-01')->assertOk();

    expect(array_key_first($response->json('days')))->toBe('2026-12-14')->and(count($response->json('days')))->toBe(31);
});

it('picks the doctor the clinic would assign for each time when no doctor is chosen, and lets a doctor be chosen', function () {
    [$shop, $service, $first] = publicClinic();
    clinicDoctor($shop, [$service], ['name' => 'Dr Nino']);
    clinicVisit($first, '2026-12-15 10:00', 30);

    $any = $this->getJson('/book/smile/availability?service_id='.$service->id.'&from=2026-12-15&to=2026-12-15')->json('slots.2026-12-15');
    $one = $this->getJson('/book/smile/availability?service_id='.$service->id.'&doctor_id='.$first->id.'&from=2026-12-15&to=2026-12-15')->json('slots.2026-12-15');

    expect($any[0]['time'])->toBe('10:00')->and($any[0]['doctorName'])->toBe('Dr Nino')
        ->and(collect($one)->pluck('time')->all())->not->toContain('10:00')
        ->and(collect($one)->pluck('doctorId')->unique()->values()->all())->toBe([$first->id]);
});

it('refuses times for a service or doctor that is not offered online', function () {
    [$shop, $service] = publicClinic();
    $stranger = clinicDoctor($shop, [], ['name' => 'Dr None']);
    $hidden = clinicDoctor($shop, [$service], ['show_on_booking_page' => false]);

    $this->getJson('/book/smile/availability?service_id=999999')->assertStatus(409)->assertJsonPath('refresh', true);
    $this->getJson('/book/smile/availability?service_id='.$service->id.'&doctor_id='.$stranger->id)->assertStatus(409)->assertJsonPath('reason', 'specialist_not_offering');
    $this->getJson('/book/smile/availability?service_id='.$service->id.'&doctor_id='.$hidden->id)->assertStatus(409);
    $this->getJson('/book/smile/availability')->assertStatus(422);
    inShop($shop, fn () => $service->update(['is_active' => false]));
    $this->getJson('/book/smile/availability?service_id='.$service->id)->assertStatus(409);
});

it('serves repeated requests from a short cache and shows a new booking at once', function () {
    [, $service] = publicClinic();
    $url = '/book/smile/availability?service_id='.$service->id.'&from=2026-12-15&to=2026-12-15';

    expect($this->getJson($url)->json('days.2026-12-15'))->toBe(16);
    $this->postJson('/book/smile/appointments', bookingPayload($service))->assertCreated();
    expect($this->getJson($url)->json('days.2026-12-15'))->toBe(15);
});

// --- Booking ---

it('books a visit for a patient: confirmed, online, priced for the doctor, linked to a customer by phone', function (string $typed) {
    [$shop, $service, $doctor] = publicClinic();
    inShop($shop, fn () => $doctor->services()->updateExistingPivot($service->id, ['price' => 7000]));

    $response = $this->postJson('/book/smile/appointments', bookingPayload($service, ['phone' => $typed, 'email' => 'nino@example.com', 'note' => 'First time']))->assertCreated();

    [$visit] = visitsAt($shop);
    expect($visit->status)->toBe(AppointmentStatus::Confirmed)
        ->and($visit->source)->toBe(AppointmentSource::Online)
        ->and($visit->doctor_id)->toBe($doctor->id)
        ->and($visit->price)->toBe(7000)
        ->and($visit->service_name)->toBe('Check-up')
        ->and($visit->patient_phone)->toBe('+995555123456')
        ->and($visit->patient_email)->toBe('nino@example.com')
        ->and($visit->note)->toBe('First time')
        ->and(inShop($shop, fn () => Customer::query()->where('phone', '+995555123456')->count()))->toBe(1)
        ->and($response->json('visit.date'))->toBe('2026-12-15')->and($response->json('visit.time'))->toBe('10:00')
        ->and($response->json('needsConfirmation'))->toBeFalse();

    $token = last(explode('/', $response->json('manageUrl')));
    expect($visit->public_token_hash)->toBe(hash('sha256', $token))->and($visit->public_token_hash)->not->toBe($token)->and(strlen($token))->toBe(40);
})->with(['spaces' => '555 12 34 56', 'international' => '+995 555 12 34 56', 'nine digits' => '555123456', 'with zeros' => '00995555123456']);

it('asks a clinic that confirms by hand to confirm, and says so', function () {
    [$shop, $service] = publicClinic(['confirmation' => 'manual']);

    $response = $this->postJson('/book/smile/appointments', bookingPayload($service))->assertCreated();

    expect(visitsAt($shop)[0]->status)->toBe(AppointmentStatus::Pending)->and($response->json('needsConfirmation'))->toBeTrue();
});

it('books the chosen doctor, or assigns one that is free when none is chosen', function () {
    [$shop, $service, $first] = publicClinic();
    $second = clinicDoctor($shop, [$service], ['name' => 'Dr Nino']);

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['doctor_id' => $second->id]))->assertCreated();
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['phone' => '599 11 11 11']))->assertCreated();
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['phone' => '599 22 22 22']))->assertStatus(409)->assertJsonPath('refresh', true);

    expect(collect(visitsAt($shop))->pluck('doctor_id')->sort()->values()->all())->toBe(collect([$first->id, $second->id])->sort()->values()->all());
});

it('gives the last slot to the first patient who books it; the other is told and shown fresh times', function () {
    [$shop, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['phone' => '599 11 11 11']))->assertCreated();
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['phone' => '599 22 22 22']))->assertStatus(409)
        ->assertJsonPath('reason', 'no_doctor')->assertJsonPath('refresh', true);

    expect(visitsAt($shop))->toHaveCount(1);
});

it('refuses a time the doctor is booked, the buffer, the day limit, and times that are not offered', function (array $change) {
    [$shop, $service, $doctor] = publicClinic(doctor: ['buffer_minutes' => 15, 'daily_limit' => 3]);
    clinicVisit($doctor, '2026-12-15 12:00', 30);

    if (($change['doctor_id'] ?? null) === 'doctor') {
        $change['doctor_id'] = $doctor->id;
    }

    $this->postJson('/book/smile/appointments', bookingPayload($service, $change))->assertStatus(409)->assertJsonPath('refresh', true);
    expect(visitsAt($shop))->toHaveCount(1);
})->with([
    'inside a visit' => [['time' => '12:00', 'doctor_id' => 'doctor']],
    'inside the buffer' => [['time' => '12:30', 'doctor_id' => 'doctor']],
    'off the grid' => [['time' => '10:10']],
    'after the shift' => [['time' => '17:45']],
    'a closed day' => [['date' => '2026-12-20']],
    'too far ahead' => [['date' => '2027-03-01']],
    'in the past' => [['date' => '2026-12-13']],
]);

it('refuses what changed since the page was loaded', function (string $change) {
    [$shop, $service, $doctor] = publicClinic();
    inShop($shop, function () use ($change, $service, $doctor, $shop) {
        $day = ['starts_at' => CarbonImmutable::parse('2026-12-15 00:00', 'Asia/Tbilisi'), 'ends_at' => CarbonImmutable::parse('2026-12-16 00:00', 'Asia/Tbilisi')];

        match ($change) {
            'service off' => $service->update(['is_active' => false]),
            'doctor off' => $doctor->update(['is_active' => false]),
            'doctor hidden' => $doctor->update(['show_on_booking_page' => false]),
            'not accepting' => $doctor->update(['accepts_bookings' => false]),
            'service left' => $doctor->services()->detach(),
            'booking off' => $shop->update(['settings' => [...$shop->settings, 'booking' => [...$shop->settings['booking'], 'enabled' => false]]]),
            'doctor away' => TimeOff::factory()->create(['shop_id' => $shop->id, 'doctor_id' => $doctor->id, ...$day]),
            'clinic closed' => TimeOff::factory()->create(['shop_id' => $shop->id, 'doctor_id' => null, ...$day]),
        };
    });

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['doctor_id' => $change === 'service left' ? null : $doctor->id]))->assertStatus(409);
    expect(visitsAt($shop))->toBeEmpty();
})->with(['service off', 'doctor off', 'doctor hidden', 'not accepting', 'service left', 'booking off', 'doctor away', 'clinic closed']);

it('refuses a time that is too soon', function () {
    [, $service] = publicClinic(['min_notice_minutes' => 300]);

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['date' => '2026-12-14', 'time' => '10:00']))->assertStatus(409)->assertJsonPath('refresh', true);
});

it('returns the same visit and the same link for a repeated submit, and books once', function () {
    [$shop, $service] = publicClinic();
    $payload = bookingPayload($service);

    $first = $this->postJson('/book/smile/appointments', $payload)->assertCreated();
    $again = $this->postJson('/book/smile/appointments', $payload)->assertCreated();

    expect(visitsAt($shop))->toHaveCount(1)->and($again->json('manageUrl'))->toBe($first->json('manageUrl'));
});

it('does not hand a visit to someone else who reuses a key', function () {
    [, $service] = publicClinic();
    $payload = bookingPayload($service);
    $this->postJson('/book/smile/appointments', $payload)->assertCreated();

    $this->postJson('/book/smile/appointments', [...$payload, 'phone' => '599 99 99 99'])->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
});

it('allows only so many upcoming visits per patient, and tells them to call', function () {
    [, $service] = publicClinic(['max_upcoming_per_patient' => 1]);
    $this->postJson('/book/smile/appointments', bookingPayload($service))->assertCreated();

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['time' => '12:00']))->assertStatus(409)
        ->assertJsonPath('reason', 'too_many')->assertJsonPath('refresh', false)
        ->assertJsonPath('message', fn (string $message) => str_contains($message, '+995322000000'));
});

it('allows one visit waiting for confirmation per patient in a clinic that confirms by hand', function () {
    [, $service] = publicClinic(['confirmation' => 'manual', 'max_upcoming_per_patient' => 5]);
    $this->postJson('/book/smile/appointments', bookingPayload($service))->assertCreated();

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['time' => '12:00']))->assertStatus(409)->assertJsonPath('reason', 'pending_exists');
});

it('does not give one patient two visits at the same time with two doctors', function () {
    [$shop, $service] = publicClinic(['max_upcoming_per_patient' => 5]);
    $second = clinicDoctor($shop, [$service]);
    $this->postJson('/book/smile/appointments', bookingPayload($service))->assertCreated();

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['doctor_id' => $second->id]))->assertStatus(409)->assertJsonPath('reason', 'patient_busy');
});

it('allows three bookings a day per phone number', function () {
    [, $service] = publicClinic(['max_upcoming_per_patient' => 20]);

    foreach (['10:00', '11:00', '12:00'] as $time) {
        $this->postJson('/book/smile/appointments', bookingPayload($service, ['time' => $time]))->assertCreated();
    }

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['time' => '13:00']))->assertStatus(409)->assertJsonPath('reason', 'phone_limit');
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['time' => '13:00', 'phone' => '599 11 11 11']))->assertCreated();
});

it('throttles creation per address to ten an hour', function () {
    [, $service] = publicClinic();

    foreach (range(1, 10) as $ignored) {
        $this->postJson('/book/smile/appointments', ['service_id' => $service->id])->assertStatus(422);
    }

    $this->postJson('/book/smile/appointments', bookingPayload($service))->assertStatus(429);
});

// --- What the form sends ---

it('refuses a bot: honeypot filled, sent too quickly, an old or forged form token, no consent', function (array $change) {
    [$shop, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service, $change))->assertStatus(422);
    expect(visitsAt($shop))->toBeEmpty();
})->with([
    'honeypot' => [['website' => 'http://spam.example']],
    'forged token' => [['form_token' => 'not encrypted']],
    'no consent' => [['consent' => false]],
    'no key' => [['idempotency_key' => '']],
    'short key' => [['idempotency_key' => 'abc']],
]);

it('refuses a form sent within three seconds of being shown', function () {
    [, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['form_token' => bookingFormToken($service, 1)]))->assertStatus(422)->assertJsonValidationErrors('form_token');
});

it('refuses wrong details', function (array $change, string $field) {
    [, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service, $change))->assertStatus(422)->assertJsonValidationErrors($field);
})->with([
    'no name' => [['name' => ''], 'name'],
    'one letter' => [['name' => 'N'], 'name'],
    'a link as a name' => [['name' => 'Buy cheap at www.spam.com'], 'name'],
    'an email as a name' => [['name' => 'bot@spam.com'], 'name'],
    'bad phone' => [['phone' => '123'], 'phone'],
    'bad email' => [['email' => 'nope'], 'email'],
    'long note' => [['note' => str_repeat('a', 101)], 'note'],
    'a pile of links' => [['note' => 'http://a.com http://b.com http://c.com'], 'note'],
    'bad date' => [['date' => '15/12/2026'], 'date'],
    'bad time' => [['time' => '25:00'], 'time'],
    'no service' => [['service_id' => null], 'service_id'],
]);

it('strips control characters, and refuses script-looking names while keeping them as plain text in a note', function () {
    [$shop, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['name' => "Nino\x00\x07  <script>alert(1)</script>"]))->assertStatus(422)->assertJsonValidationErrors('name');
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['name' => "Nino\x00\x07  Beridze\u{202E}", 'note' => "Line one\r\n\r\n\r\n\r\nLine\x08 two <script>alert(1)</script>"]))->assertCreated();

    [$visit] = visitsAt($shop);
    expect($visit->patient_name)->toBe('Nino Beridze')->and($visit->note)->toBe("Line one\n\nLine two <script>alert(1)</script>");
});

it('remembers the language the patient used, for the email', function () {
    [$shop, $service] = publicClinic();
    $this->withUnencryptedCookie('locale', 'en');

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['email' => 'nino@example.com']))->assertCreated();

    expect(visitsAt($shop)[0]->patient_locale)->toBe('en');
});

it('never lets the booking page reach another clinic’s data through a service or doctor id', function () {
    [$shop, $service] = publicClinic();
    [, $other] = bookingClinic();
    $other->update(['booking_slug' => 'other', 'booking_page_enabled' => true]);
    $otherService = clinicService($other);
    $otherDoctor = clinicDoctor($other, [$otherService]);

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['doctor_id' => $otherDoctor->id]))->assertStatus(409);
    $this->postJson('/book/smile/appointments', bookingPayload($otherService, ['form_token' => bookingFormToken($service)]))->assertStatus(409);
    $this->getJson('/book/smile/availability?service_id='.$otherService->id)->assertStatus(409);
    expect(visitsAt($shop))->toBeEmpty()->and(visitsAt($other))->toBeEmpty();
});

// --- Next free time (the hint under each doctor) ---

it('tells the first free time of each doctor and of the earliest one for a service', function () {
    [$shop, $service, $first] = publicClinic();
    $second = clinicDoctor($shop, [$service], ['name' => 'Dr Nino']);
    clinicVisit($first, '2026-12-15 10:00', 30);

    $response = $this->getJson('/book/smile/next-free?service_id='.$service->id)->assertOk();

    expect($response->json("doctors.{$second->id}.date"))->not->toBeNull()
        ->and($response->json("doctors.{$first->id}.date"))->not->toBeNull()
        ->and($response->json('any.date'))->not->toBeNull()
        ->and($response->json('any.doctorName'))->not->toBeNull();
});

it('gives null for a doctor with no free time soon and hides doctors who are not offered', function () {
    [$shop, $service, $doctor] = publicClinic();
    $hidden = clinicDoctor($shop, [$service], ['show_on_booking_page' => false]);
    inShop($shop, fn () => $doctor->update(['is_active' => false]));
    Cache::flush();

    $response = $this->getJson('/book/smile/next-free?service_id='.$service->id)->assertOk();

    expect($response->json('doctors'))->not->toHaveKey((string) $hidden->id)
        ->and($response->json('doctors.'.$doctor->id))->toBeNull();
});

it('refuses next-free for an inactive service, a missing id and a page that is off', function () {
    [$shop, $service] = publicClinic();

    $this->getJson('/book/smile/next-free')->assertStatus(422);
    inShop($shop, fn () => $service->update(['is_active' => false]));
    $this->getJson('/book/smile/next-free?service_id='.$service->id)->assertStatus(409)->assertJsonPath('reason', 'service_gone');
    $this->getJson('/book/nowhere/next-free?service_id=1')->assertNotFound();
});

it('refuses a client name without two letters, such as emoji only, and keeps Georgian names', function () {
    [$shop, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['name' => '😀😀']))->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['name' => '12 34']))->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['name' => 'ნინო 😀']))->assertCreated();
});
