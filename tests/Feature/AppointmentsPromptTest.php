<?php

use App\Enums\AppointmentKind;
use App\Models\Shop;
use App\Services\Assistant\AppointmentsPrompt;
use App\Services\Assistant\ClinicPrompt;

/*
| The assistant of an appointments business talks about clients and specialists, never patients, doctors or
| emergencies, and keeps the clinic's booking rules; a clinic's own prompt is not touched.
*/

it('tells the assistant of a barbershop about clients, with no medical rules', function (bool $booking) {
    [, $shop] = barbershopSiteForPrompt(AppointmentKind::Barbershop);

    $prompt = inShop($shop, fn (): string => app(AppointmentsPrompt::class)->instructions($shop, $booking));

    expect($prompt)->toContain('client', 'barbershop', 'prefer a particular barber', 'Haircut')
        ->and(preg_match('/\b(patients?|doctors?|clinics?|emergency|112|diagnos)/i', $prompt))->toBe(0);

    if ($booking) {
        expect($prompt)->toContain('"find_times"', 'Specialists who take bookings');
    }
})->with([false, true]);

it('asks about the idea, size and placement for a tattoo studio', function () {
    [, $shop] = barbershopSiteForPrompt(AppointmentKind::Tattoo);

    expect(inShop($shop, fn (): string => app(AppointmentsPrompt::class)->instructions($shop, true)))->toContain('placement', 'consultation');
});

it('lets the assistant offer the booking page as another way to book, only when the page is on', function () {
    [, $shop] = barbershopSiteForPrompt(AppointmentKind::Barbershop);
    $url = route('book.show', 'sharp-barbers');
    $prompt = fn (): string => inShop($shop, fn (): string => app(AppointmentsPrompt::class)->instructions($shop->refresh(), true));

    expect($prompt())->not->toContain('Online booking page');

    $shop->forceFill(['booking_slug' => 'sharp-barbers', 'booking_page_enabled' => true])->save();

    expect($prompt())->toContain('Online booking page of the business: '.$url, 'The app itself adds a line');
});

it('words the answer\'s fields for a client without renaming them', function () {
    [, $shop] = barbershopSiteForPrompt(AppointmentKind::Barbershop);
    $schema = app(AppointmentsPrompt::class)->schema($shop, true);

    expect($schema['properties']['action']['required'])->toContain('doctor')
        ->and($schema['properties']['action']['properties']['name']['description'])->toContain('client')
        ->and(json_encode($schema))->not->toMatch('/patient/i');
});

it('leaves the clinic prompt as it was', function () {
    [, $shop] = bookingClinic();

    $prompt = inShop($shop, fn (): string => app(ClinicPrompt::class)->instructions($shop, true));

    expect($prompt)->toContain('patient', 'Medical safety', 'call 112', 'Urgent symptoms or a complaint: never an action');
});

function barbershopSiteForPrompt(AppointmentKind $kind): array
{
    $shop = Shop::factory()->create(['business_type' => 'appointments', 'name' => 'Sharp Barbers', 'settings' => ['appointment_kind' => $kind->value, 'booking' => [
        'hours' => array_map(fn (int $day): array => ['weekday' => $day, 'start' => '10:00', 'end' => '18:00'], range(1, 6)),
    ]]]);
    $service = clinicService($shop, 30, ['name' => 'Haircut', 'price' => 2500]);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);

    return [null, $shop];
}
