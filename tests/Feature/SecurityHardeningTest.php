<?php

use App\Mail\InviteMail;
use App\Mail\PatientAppointmentMail;
use App\Models\Invite;
use App\Models\User;
use App\Services\Auth\InviteService;
use App\Services\Booking\PublicBooking;
use App\Support\MailText;
use App\Support\Redactor;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

it('shows a name made of markdown as plain text in the patient email', function () {
    $mail = new PatientAppointmentMail('received', '[Pay now](//evil.shop/pay)', null, null, '[Verify your card](//evil.shop/login)', '`code` **bold**', 'Dr [x](//evil.shop)', now()->toIso8601String(), null, true);
    $html = $mail->render();

    expect($html)->not->toContain('href="//evil.shop')->not->toContain('evil.shop/login"')->not->toMatch('/<a [^>]*evil\.shop/')
        ->and($html)->toContain('Verify your card');
    expect(MailText::escape("a\r\nb [x](y)"))->toBe('a b \[x\]\(y\)');
});

it('does not turn an inviter or shop name into a link in the invite email', function () {
    $html = (new InviteMail('https://example.test/i/abc', '[Shop](//evil.shop)', '[Me](//evil.shop)'))->render();

    expect($html)->not->toMatch('/<a [^>]*evil\.shop/');
});

it('refuses a public booking name with brackets, backticks or backslashes', function (string $name) {
    [, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['name' => $name]))->assertStatus(422)->assertJsonValidationErrors('name');
})->with(['[Verify your card](//evil.shop/login)', 'Nino <b>', 'Nino `x`', 'Nino \\ Beridze', 'Nino (card)']);

it('keeps lone carriage returns and injected properties out of the calendar file', function () {
    [$shop, $service, $doctor] = publicClinic();
    $shop->update(['name' => "Smile\rBEGIN:VEVENT", 'address' => "Rustaveli\rATTENDEE:mailto:x@evil.test", 'city' => "Tbilisi\nX-EVIL:1"]);
    $doctor->update(['name' => "Dr\rBEGIN:VALARM"]);
    $visit = clinicVisit($doctor, '2026-12-15 10:00', 30, ['service_name' => "Check\r\nUID:evil"]);

    $ics = inShop($shop, fn () => app(PublicBooking::class)->invite($shop->fresh(), $visit));
    $lines = preg_split('/\r\n/', trim($ics));

    expect($ics)->not->toMatch('/\r(?!\n)/')
        ->and(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'BEGIN:VEVENT')))->toHaveCount(1)
        ->and(array_filter($lines, fn (string $line): bool => preg_match('/^(ATTENDEE|X-EVIL|BEGIN:VALARM|UID:evil)/', $line) === 1))->toBeEmpty();
});

it('does not give plans away unless free billing is switched on by hand', function () {
    expect(config('businessos.billing.self_serve'))->toBeTrue();
    $source = file_get_contents(config_path('businessos.php'));

    expect($source)->toContain("env('BILLING_SELF_SERVE', false)");
});

it('stops the plan seat limit for doctors and keeps the seat lock working', function () {
    [$owner, $shop] = bookingClinic();
    $shop->update(['settings' => [...($shop->settings ?? []), 'plan' => 'clinic_solo']]);
    expect($shop->fresh()->doctorSeats())->toBe(1);

    $this->actingAs($owner);
    Mail::fake();
    $this->post(route('doctors.invite'), ['channel' => 'email', 'email' => 'a@example.com'])->assertSessionHasNoErrors();
    $this->post(route('doctors.invite'), ['channel' => 'email', 'email' => 'b@example.com'])->assertSessionHasErrors('plan');

    expect(inShop($shop, fn () => Invite::query()->pending()->count()))->toBe(1);
});

it('refuses an invite past the team seats inside the seat lock', function () {
    [, $shop] = bookingClinic();
    $shop->update(['settings' => [...($shop->settings ?? []), 'plan' => 'clinic_solo']]);
    $inviter = User::factory()->owner($shop)->create();
    $seats = (int) $shop->fresh()->teamSeats();
    $service = app(InviteService::class);

    for ($i = 0; $i < $seats; $i++) {
        inShop($shop, fn () => $service->create($shop->fresh(), $inviter, "p{$i}@example.com", null));
    }

    expect(fn () => inShop($shop, fn () => $service->create($shop->fresh(), $inviter, 'over@example.com', null)))->toThrow(ValidationException::class)
        ->and(inShop($shop, fn () => Invite::query()->count()))->toBe($seats);
});

it('refuses a form token that is old, from another clinic or already used for another booking', function () {
    [$shop, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['form_token' => bookingFormToken($service, 7300)]))->assertStatus(422)->assertJsonValidationErrors('form_token');
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['form_token' => Crypt::encryptString(now()->subMinute()->timestamp.'|'.($shop->id + 99).'|abc')]))->assertStatus(422)->assertJsonValidationErrors('form_token');
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['form_token' => Crypt::encryptString((string) now()->subMinute()->timestamp)]))->assertStatus(422)->assertJsonValidationErrors('form_token');

    $token = bookingFormToken($service);
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['form_token' => $token, 'time' => '10:00']))->assertCreated();
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['form_token' => $token, 'time' => '11:00', 'phone' => '555 98 76 54']))
        ->assertStatus(422)->assertJsonValidationErrors('form_token');
});

it('tells people to try later once a clinic got too many public bookings in an hour', function () {
    [, $service] = publicClinic();
    config(['businessos.booking.public_per_hour' => 2]);

    foreach (['10:00', '11:00'] as $i => $time) {
        $this->postJson('/book/smile/appointments', bookingPayload($service, ['time' => $time, 'phone' => '555 00 00 0'.$i]))->assertCreated();
    }

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['time' => '12:00', 'phone' => '555 00 00 09']))
        ->assertStatus(429)->assertJsonPath('reason', 'shop_limit');
});

it('scrubs tokens and keys out of text before it is logged', function () {
    $text = 'GET https://graph.facebook.com/me?access_token=EAAGabc123456789xyz&x=1 Authorization: Bearer abc.def-123 shpat_0123456789abcdef sk-ant-api03-AbC_dEf-123 {"client_secret":"s3cret"}';
    $clean = Redactor::scrub($text);

    expect($clean)->not->toContain('EAAGabc')->not->toContain('abc.def-123')->not->toContain('shpat_0123')->not->toContain('sk-ant-api03')->not->toContain('s3cret')
        ->and($clean)->toContain('x=1')
        ->and(Redactor::scrub(null))->toBe('');
});
