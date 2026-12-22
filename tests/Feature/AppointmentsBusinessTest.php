<?php

use App\Enums\AppointmentKind;
use App\Enums\BusinessType;
use App\Enums\Currency;
use App\Enums\Plan;
use App\Exceptions\BookingRefused;
use App\Mail\PatientAppointmentMail;
use App\Models\Appointment;
use App\Models\Shop;
use App\Models\User;
use App\Support\Duration;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * An appointments business (barbershop, salon...) with the clinic's booking engine, open Mon-Sat 10:00-18:00.
 *
 * @return array{0: User, 1: Shop}
 */
function appointmentsOwner(AppointmentKind $kind = AppointmentKind::Barbershop): array
{
    test()->travelTo(CarbonImmutable::parse('2026-12-14 08:00', 'Asia/Tbilisi'));

    $shop = Shop::factory()->appointments($kind)->create(['settings' => ['appointment_kind' => $kind->value, 'booking' => [
        'hours' => array_map(fn (int $day): array => ['weekday' => $day, 'start' => '10:00', 'end' => '18:00'], range(1, 6)),
    ]]]);

    return [User::factory()->owner($shop)->create(), $shop];
}

/**
 * @return array{0: User, 1: Shop}
 */
function clinicOwnerOnly(): array
{
    $shop = Shop::factory()->clinic()->create();

    return [User::factory()->owner($shop)->create(), $shop];
}

it('lets a new owner sign up as an appointments business with what it does', function () {
    Mail::fake();

    $this->post('/register', [
        'business_type' => 'appointments', 'appointment_kind' => 'nails', 'name' => 'Nino Beridze', 'shop_name' => 'Nino Nails', 'country' => 'GE',
        'email' => 'nino@example.com', 'phone' => '555 12 34 56', 'password' => 'Tbilisi-Shop-2026', 'password_confirmation' => 'Tbilisi-Shop-2026', 'terms' => '1',
    ])->assertRedirect(route('verification.notice'));

    $shop = Shop::sole();
    expect($shop->business_type)->toBe(BusinessType::Appointments)
        ->and($shop->appointmentKind())->toBe(AppointmentKind::Nails)
        ->and($shop->plan())->toBe(Plan::AppointmentsStudio)
        ->and($shop->hasBookings())->toBeTrue()
        ->and($shop->isClinic())->toBeFalse();
});

it('requires a kind for an appointments business at sign-up and refuses an unknown kind', function () {
    Mail::fake();
    $data = ['business_type' => 'appointments', 'name' => 'Nino Beridze', 'shop_name' => 'Nino Studio', 'country' => 'GE', 'email' => 'nino@example.com',
        'password' => 'Tbilisi-Shop-2026', 'password_confirmation' => 'Tbilisi-Shop-2026', 'terms' => '1'];

    $this->post('/register', [...$data, 'appointment_kind' => 'dentist'])->assertSessionHasErrors('appointment_kind');
    $this->post('/register', $data)->assertSessionHasErrors('appointment_kind');
    $this->post('/register', [...$data, 'appointment_kind' => 'other'])->assertRedirect(route('verification.notice'));

    expect(Shop::sole()->appointmentKind())->toBe(AppointmentKind::Other);
});

it('gives the sign-up page the kinds and the appointments trial plan', function () {
    $this->get('/register?type=appointments')->assertInertia(fn (Assert $page) => $page->component('Auth/Register')
        ->where('businessType', 'appointments')
        ->has('appointmentKinds', count(AppointmentKind::choices()))
        ->where('appointmentKinds.0.value', 'barbershop')
        ->where('trial.appointmentsPlan', 'Studio'));
});

it('does not store a kind for any other business type', function () {
    Mail::fake();

    $this->post('/register', [
        'business_type' => 'responder', 'appointment_kind' => 'nails', 'name' => 'Nino Beridze', 'shop_name' => 'Smile', 'country' => 'GE', 'email' => 'nino@example.com',
        'password' => 'Tbilisi-Shop-2026', 'password_confirmation' => 'Tbilisi-Shop-2026', 'terms' => '1',
    ])->assertRedirect(route('verification.notice'));

    expect(Shop::sole()->settings['appointment_kind'] ?? null)->toBeNull();
});

it('opens the calendar and services to an appointments business, shares its kind, and keeps shop screens away', function () {
    [$owner] = appointmentsOwner(AppointmentKind::Spa);
    $this->actingAs($owner);

    $this->get(route('calendar.index'))->assertOk();
    $this->get(route('knowledge.index'))->assertOk();
    $this->get(route('services.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Services/Index')
        ->where('shop.businessType', 'appointments')
        ->where('shop.appointmentKind', 'spa'));
    $this->get(route('doctors.index'))->assertOk();
    $this->get(route('orders.index'))->assertNotFound();
    $this->get('/login')->assertRedirect(route('calendar.index'));
});

it('keeps an online shop out of the appointments screens and a clinic without a kind', function () {
    [$owner] = ownerWithShop();
    $this->actingAs($owner);
    $this->get(route('calendar.index'))->assertNotFound();
    $this->get(route('services.index'))->assertNotFound();

    [$clinicOwner] = clinicOwnerOnly();
    $this->actingAs($clinicOwner);
    $this->get(route('calendar.index'))->assertOk();
    $this->get(route('services.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('shop.appointmentKind', null));
});

it('lets the owner change what the business does', function () {
    [$owner, $shop] = appointmentsOwner();
    $this->actingAs($owner);

    $this->put(route('settings.shop.update'), ['name' => $shop->name, 'appointment_kind' => 'tattoo'])->assertSessionHasNoErrors();
    expect($shop->refresh()->appointmentKind())->toBe(AppointmentKind::Tattoo);

    $this->put(route('settings.shop.update'), ['name' => $shop->name, 'appointment_kind' => 'dentist'])->assertSessionHasErrors('appointment_kind');
});

it('limits the specialists by the appointments plans', function () {
    [$owner, $shop] = appointmentsOwner();
    $shop->update(['settings' => [...$shop->settings, 'plan' => 'appointments_solo']]);

    expect($shop->refresh()->plan())->toBe(Plan::AppointmentsSolo)
        ->and($shop->doctorSeats())->toBe(1)
        ->and(Plan::forType(BusinessType::Appointments))->toBe([Plan::AppointmentsSolo, Plan::AppointmentsTeam, Plan::AppointmentsStudio, Plan::AppointmentsNetwork])
        ->and(Plan::defaultFor(BusinessType::Appointments))->toBe(Plan::AppointmentsTeam)
        ->and(Plan::AppointmentsTeam->isPopular())->toBeTrue()
        ->and(Plan::AppointmentsNetwork->doctorSeats())->toBe(20)
        ->and(Plan::AppointmentsSolo->monthlyPrice(Currency::Gel))->toBe(9900);

    clinicDoctor($shop, []);
    $this->actingAs($owner);

    $this->post(route('doctors.invite'), ['channel' => 'email', 'email' => 'one@example.com'])->assertSessionHasErrors('plan');
});

it('never lets an appointments business buy a clinic plan, nor a clinic an appointments one', function () {
    config(['businessos.billing.self_serve' => true]);
    [$owner] = appointmentsOwner();
    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'clinic_solo', 'period' => 'monthly'])->assertSessionHasErrors('plan');

    [$clinicOwner] = clinicOwnerOnly();
    $this->actingAs($clinicOwner)->put('/settings/plan', ['plan' => 'appointments_solo', 'period' => 'monthly'])->assertSessionHasErrors('plan');
});

it('takes online bookings for an appointments business, with everyday words', function () {
    [, $shop] = appointmentsOwner(AppointmentKind::Barbershop);
    $shop->update(['name' => 'Sharp Cuts', 'phone' => '+995322000000', 'booking_slug' => 'sharp', 'booking_page_enabled' => true]);
    $service = clinicService($shop, 30, ['name' => 'Haircut', 'price' => 2500]);
    clinicDoctor($shop, [$service], ['name' => 'Giorgi']);

    $this->get('/book/sharp')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Book/Show')
        ->where('clinic.name', 'Sharp Cuts')
        ->where('clinic.businessType', 'appointments')
        ->where('clinic.appointmentKind', 'barbershop'));

    $this->postJson('/book/sharp/appointments', bookingPayload($service, ['time' => '10:00']))->assertSuccessful();
    expect(inShop($shop, fn () => Appointment::query()->count()))->toBe(1);

    $this->postJson('/book/sharp/appointments', bookingPayload($service, ['time' => '10:00', 'name' => 'Other Person', 'phone' => '555 99 88 77']))
        ->assertStatus(409)
        ->assertJsonPath('message', fn (string $message) => ! str_contains(strtolower($message), 'doctor') && ! str_contains(strtolower($message), 'patient'));
});

it('gives a clinic page no kind and keeps the clinic words', function () {
    [, $shop] = publicClinic();

    $this->get('/book/smile')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('clinic.businessType', 'clinic')->where('clinic.appointmentKind', null));

    expect((new BookingRefused('no_doctor'))->getMessage())->toContain('doctor');
});

it('words a refusal for an appointments business without doctor or patient', function () {
    [, $shop] = appointmentsOwner();

    $message = app(CurrentShop::class)->runAs($shop, fn () => (new BookingRefused('patient_busy'))->getMessage());

    expect($message)->toContain('client')->not->toContain('patient');
});

it('swaps the words of the email to a client of an appointments business', function () {
    $mail = new PatientAppointmentMail('received', 'Sharp Cuts', null, null, 'Nino', 'Haircut', 'Giorgi', now()->toIso8601String(), null, true);

    expect($mail->envelope()->subject)->toBe('Your booking request at Sharp Cuts');
    $html = $mail->render();
    expect($html)->toContain('Sharp Cuts will confirm your booking soon')->not->toContain('The clinic');

    $plain = new PatientAppointmentMail('received', 'Sharp Cuts', null, null, 'Nino', 'Haircut', 'Giorgi', now()->toIso8601String(), null);
    expect($plain->render())->toContain('The clinic will confirm your visit soon');
});

it('confirms an appointments booking by the business name in the email subject and text', function () {
    $mail = new PatientAppointmentMail('confirmed', 'Sharp Cuts', null, null, 'Nino', 'Haircut', 'Giorgi', now()->toIso8601String(), 'https://example.test/v', true);

    expect($mail->envelope()->subject)->toBe('Your booking at Sharp Cuts is confirmed')
        ->and($mail->render())->toContain('Your booking at Sharp Cuts is confirmed. See you soon!', 'See or change your booking')->not->toContain('The business confirmed');

    foreach (['moved' => 'was moved', 'cancelled' => 'is cancelled', 'declined' => 'was declined'] as $kind => $words) {
        expect((new PatientAppointmentMail($kind, 'Sharp Cuts', null, null, 'Nino', 'Haircut', null, now()->toIso8601String(), null, true))->envelope()->subject)->toContain('Sharp Cuts', $words);
    }
});

it('formats durations the same way everywhere and shows free services as free', function () {
    expect(Duration::format(45))->toBe('45 min')
        ->and(Duration::format(60))->toBe('1 h')
        ->and(Duration::format(90))->toBe('1 h 30 min')
        ->and(Duration::format(240))->toBe('4 h')
        ->and(Money::price(0))->toBe('Free')
        ->and(Money::price(2500))->toBe('25 ₾');
});
