<?php

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\ShopRole;
use App\Jobs\SendSmsMessage;
use App\Mail\PatientAppointmentMail;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\OpsAlert;
use App\Models\Shop;
use App\Models\SmsMessage;
use App\Notifications\AppointmentNotification;
use App\Services\Booking\ClinicTime;
use App\Services\Sms\AppointmentSms;
use App\Services\Sms\AppointmentSmsText;
use App\Services\Sms\ManageLink;
use App\Services\Sms\SmsProvider;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * A clinic with text messages switched on by the owner and by the app, "now" at the given Tbilisi time on Monday 14 Dec 2026.
 *
 * @param  array<string, mixed>  $rules
 * @return array{0: Shop, 1: Doctor}
 */
function smsClinic(array $rules = ['sms_enabled' => true], string $now = '11:00'): array
{
    config(['services.sms.enabled' => true, 'services.sms.driver' => 'log']);
    [, $shop] = bookingClinic($rules);
    test()->travelTo(CarbonImmutable::parse("2026-12-14 {$now}", 'Asia/Tbilisi'));
    $shop->update(['name' => 'Salon Nino', 'phone' => '+995322000000']);

    return [$shop->refresh(), clinicDoctor($shop)];
}

/**
 * @param  array<string, mixed>  $attributes
 */
function smsVisit(Shop $shop, Doctor $doctor, string $at = '2026-12-16 11:00', array $attributes = []): Appointment
{
    return clinicVisit($doctor, $at, 30, ['patient_phone' => '+995 555 12 34 56', 'source' => AppointmentSource::Staff, ...$attributes]);
}

function smsRows(Shop $shop): Collection
{
    return SmsMessage::withoutGlobalScopes()->where('shop_id', $shop->id)->orderBy('id')->get();
}

function tellClient(Shop $shop, Appointment $appointment, string $event = 'confirmed'): ?SmsMessage
{
    return inShop($shop, fn () => app(AppointmentSms::class)->told($appointment, $event));
}

it('sends nothing while the owner has not switched text messages on', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic([]);

    tellClient($shop, smsVisit($shop, $doctor));

    expect(smsRows($shop))->toBeEmpty()->and(BookingRules::for($shop)->smsEnabled)->toBeFalse();
    Bus::assertNothingDispatched();
});

it('queues a confirmation in the daytime and writes it in the client’s language', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic();

    $message = tellClient($shop, smsVisit($shop, $doctor));

    expect($message->status)->toBe('queued')->and($message->kind)->toBe('confirmed')->and($message->phone)->toBe('995555123456')
        ->and($message->text)->toContain('Salon Nino')->toContain('16.12 11:00')->toContain('/c/')
        ->and($message->segments)->toBeLessThanOrEqual(2);
    Bus::assertDispatched(SendSmsMessage::class, fn (SendSmsMessage $job): bool => $job->smsMessageId === $message->id && $job->delay === null);
});

it('writes the text in Georgian for a Georgian shop, in English when the client asked for it, with the name cut to 20 characters', function () {
    Bus::fake();
    app()->setLocale('ka');
    [$shop, $doctor] = smsClinic();
    $shop->update(['name' => 'A very long business name indeed']);

    $georgian = tellClient($shop, smsVisit($shop, $doctor));
    $english = tellClient($shop, smsVisit($shop, $doctor, '2026-12-17 11:00', ['patient_locale' => 'en']));

    expect($georgian->text)->toStartWith('A very long business:')->toContain('დადასტურებულია')
        ->and($english->text)->toContain('booking confirmed')
        ->and($georgian->length)->toBeGreaterThan(70)->and($georgian->segments)->toBe(2);
});

it('confirms at once, even at night, whoever made the booking', function (AppointmentSource $source) {
    Bus::fake();
    [$shop, $doctor] = smsClinic(now: '02:00');

    tellClient($shop, smsVisit($shop, $doctor, attributes: ['source' => $source]));

    Bus::assertDispatched(SendSmsMessage::class, fn (SendSmsMessage $job): bool => $job->delay === null);
})->with([AppointmentSource::Online, AppointmentSource::Assistant, AppointmentSource::Staff]);

it('holds a night-time move until 10:00, but not one about a visit within 3 hours', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic(now: '02:00');

    tellClient($shop, smsVisit($shop, $doctor, '2026-12-16 11:00'), 'moved');
    tellClient($shop, smsVisit($shop, $doctor, '2026-12-14 04:00', ['patient_phone' => '599 11 22 33']), 'moved');

    $dispatched = Bus::dispatched(SendSmsMessage::class);
    expect($dispatched)->toHaveCount(2)
        ->and($dispatched[0]->delay->equalTo(ClinicTime::at($shop, '2026-12-14', '10:00')))->toBeTrue()
        ->and($dispatched[1]->delay)->toBeNull();
});

it('holds a late-evening move until the next morning', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic(now: '22:30');

    tellClient($shop, smsVisit($shop, $doctor, '2026-12-17 11:00'), 'moved');

    expect(Bus::dispatched(SendSmsMessage::class)[0]->delay->equalTo(ClinicTime::at($shop, '2026-12-15', '10:00')))->toBeTrue();
});

it('never sends the same confirmation twice, but tells about every move', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic();
    $visit = smsVisit($shop, $doctor);

    tellClient($shop, $visit);
    tellClient($shop, $visit);
    tellClient($shop, $visit, 'moved');
    tellClient($shop, $visit, 'moved');

    expect(smsRows($shop)->pluck('kind')->all())->toBe(['confirmed', 'moved', 'moved']);
});

it('says nothing about a request received or declined', function (string $event) {
    Bus::fake();
    [$shop, $doctor] = smsClinic();

    tellClient($shop, smsVisit($shop, $doctor), $event);

    expect(smsRows($shop))->toBeEmpty();
})->with(['received', 'declined']);

it('records why no message went for a number that is not a Georgian mobile', function (?string $phone) {
    Bus::fake();
    [$shop, $doctor] = smsClinic();

    $message = tellClient($shop, smsVisit($shop, $doctor, attributes: ['patient_phone' => $phone]));

    expect($message->status)->toBe('skipped_number')->and($message->phone)->toBeNull();
    Bus::assertNothingDispatched();
})->with([null, '+995 32 2 123 456', '+44 7700 900123', '12345']);

it('skips shops outside Georgia and shops that do not take bookings', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic();
    $visit = smsVisit($shop, $doctor);
    $shop->update(['country' => 'DE']);
    $plain = Shop::factory()->create(['settings' => ['booking' => ['sms_enabled' => true]]]);

    expect(tellClient($shop->refresh(), $visit))->toBeNull()->and(tellClient($plain, $visit))->toBeNull();
    Bus::assertNothingDispatched();
});

it('records skipped_disabled when the app’s switch is off or UBill has no key', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic();

    config(['services.sms.enabled' => false]);
    $off = tellClient($shop, smsVisit($shop, $doctor));

    config(['services.sms.enabled' => true, 'services.sms.driver' => 'ubill', 'services.sms.ubill.key' => null]);
    $noKey = tellClient($shop, smsVisit($shop, $doctor, '2026-12-17 11:00'));

    expect($off->status)->toBe('skipped_disabled')->and($noKey->status)->toBe('skipped_disabled');
    Bus::assertNothingDispatched();
});

it('stops at the plan’s monthly allowance and tells the owner once a month', function () {
    Bus::fake();
    Notification::fake();
    [$shop, $doctor] = smsClinic();
    $owner = $shop->recipients(ShopRole::Owner)->first();
    $perText = tellClient($shop, smsVisit($shop, $doctor))->segments;
    config(["businessos.plans.{$shop->plan()->value}.sms" => $perText * 2]);

    foreach (['2026-12-17', '2026-12-18', '2026-12-19'] as $day) {
        tellClient($shop, smsVisit($shop, $doctor, "{$day} 11:00"));
    }

    expect(smsRows($shop)->pluck('status')->all())->toBe(['queued', 'queued', 'skipped_cap', 'skipped_cap']);
    Notification::assertSentToTimes($owner, AppointmentNotification::class, 1);
});

it('counts the allowance per shop and per month', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic();
    [$other, $otherDoctor] = smsClinic();
    $perText = tellClient($shop, smsVisit($shop, $doctor, '2026-12-20 11:00'))->segments;
    config(["businessos.plans.{$shop->plan()->value}.sms" => $perText]);
    SmsMessage::withoutGlobalScopes()->delete();

    tellClient($shop, smsVisit($shop, $doctor));
    expect(tellClient($other, smsVisit($other, $otherDoctor))->status)->toBe('queued');

    $this->travelTo(CarbonImmutable::parse('2027-01-05 11:00', 'Asia/Tbilisi'));

    expect(tellClient($shop, smsVisit($shop, $doctor, '2027-01-07 11:00'))->status)->toBe('queued')
        ->and(inShop($other, fn () => SmsMessage::query()->count()))->toBe(1);
});

it('keeps each shop’s messages to itself', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic();
    [$other] = smsClinic();

    tellClient($shop, smsVisit($shop, $doctor));

    expect(inShop($other, fn () => SmsMessage::query()->count()))->toBe(0)->and(inShop($shop, fn () => SmsMessage::query()->count()))->toBe(1);
});

it('stops everything at the monthly limit and alerts the operators once', function () {
    Bus::fake();
    Mail::fake();
    config(['services.sms.max_per_month' => 2]);
    [$shop, $doctor] = smsClinic();

    foreach (['2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19'] as $day) {
        tellClient($shop, smsVisit($shop, $doctor, "{$day} 11:00"));
    }

    expect(smsRows($shop)->pluck('status')->all())->toBe(['queued', 'queued', 'skipped_cap', 'skipped_cap'])
        ->and(OpsAlert::query()->where('key', 'sms-monthly-cap')->count())->toBe(1);
});

it('sends through the provider, once, and records the provider id', function () {
    config(['services.sms.driver' => 'ubill', 'services.sms.ubill.key' => 'KEY-SECRET-1', 'services.sms.ubill.brand_id' => '7']);
    Http::fake(['api.ubill.dev/*' => Http::response(['statusID' => 0, 'smsID' => 'sms-77'])]);
    [$shop, $doctor] = smsClinic();
    config(['services.sms.driver' => 'ubill']);

    $message = tellClient($shop, smsVisit($shop, $doctor));

    expect($message->refresh()->status)->toBe('sent')->and($message->provider_id)->toBe('sms-77')->and($message->sent_at)->not->toBeNull();
    Http::assertSent(fn ($request): bool => $request['numbers'] === [995555123456] && str_contains($request['text'], 'Salon Nino'));

    (new SendSmsMessage($message->id))->handle(app(SmsProvider::class), app(CurrentShop::class), app(AppointmentSmsText::class));
    Http::assertSentCount(1);
});

it('records a refusal, with no key in it, and never sends again', function () {
    config(['services.sms.driver' => 'ubill', 'services.sms.ubill.key' => 'KEY-SECRET-1', 'services.sms.ubill.brand_id' => '7']);
    Http::fake(['api.ubill.dev/*' => Http::response(['statusID' => 9, 'message' => 'No credit for key=KEY-SECRET-1'])]);
    [$shop, $doctor] = smsClinic();
    config(['services.sms.driver' => 'ubill']);

    $message = tellClient($shop, smsVisit($shop, $doctor))->refresh();

    expect($message->status)->toBe('failed')->and($message->error)->not->toContain('KEY-SECRET-1');
    Http::assertSentCount(1);
});

it('does not send a delayed message about a visit that was cancelled meanwhile', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic();
    $visit = smsVisit($shop, $doctor);
    $message = tellClient($shop, $visit);

    inShop($shop, fn () => $visit->update(['status' => AppointmentStatus::Cancelled]));
    (new SendSmsMessage($message->id))->handle(app(SmsProvider::class), app(CurrentShop::class), app(AppointmentSmsText::class));

    expect($message->refresh()->status)->toBe('skipped_stale');
});

it('texts a patient who books on the public page, and still emails them', function () {
    Bus::fake();
    Mail::fake();
    config(['services.sms.enabled' => true]);
    [$shop, $service] = publicClinic(['sms_enabled' => true]);

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['email' => 'nino@example.com']))->assertCreated();

    expect(smsRows($shop)->pluck('kind', 'status')->all())->toBe(['queued' => 'confirmed']);
    Bus::assertDispatched(SendSmsMessage::class);
    Mail::assertQueued(PatientAppointmentMail::class);
});

it('texts a client when the team moves or cancels their visit, and not when it is switched off', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic();
    $owner = $shop->recipients(ShopRole::Owner)->first();
    $visit = smsVisit($shop, $doctor);

    $this->actingAs($owner)->post(route('appointments.cancel', $visit))->assertRedirect();

    expect(smsRows($shop)->pluck('kind')->all())->toBe(['cancelled'])->and(smsRows($shop)[0]->text)->toContain('გაუქმებულია');
});

it('puts the cancel link in confirmed and moved texts but not in a cancelled one, and keeps it out of the log', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic();
    $visit = smsVisit($shop, $doctor);

    $confirmed = tellClient($shop, $visit);
    $moved = tellClient($shop, $visit, 'moved');
    $cancelled = tellClient($shop, $visit, 'cancelled');
    $link = ManageLink::urlFor($visit);

    expect($confirmed->text)->toContain($link)->and($moved->text)->toContain($link)->and($cancelled->text)->not->toContain('/c/')->toContain('+995322000000')
        ->and(strlen($link))->toBeLessThan(60);
});

it('shows a booking behind its link and cancels it inside the notice window', function () {
    [$shop, $doctor] = smsClinic(['sms_enabled' => true, 'cancel_notice_hours' => 24]);
    $visit = smsVisit($shop, $doctor, '2026-12-16 11:00');
    $token = ManageLink::tokenFor($visit);

    $this->get("/c/{$token}")->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn ($page) => $page->component('Book/Manage')->where('visit.canCancel', true)->where('visit.time', '11:00'));
    $this->post("/c/{$token}/cancel")->assertRedirect();

    expect(inShop($shop, fn () => $visit->fresh()->status))->toBe(AppointmentStatus::Cancelled);
});

it('refuses to cancel inside the notice window', function () {
    [$shop, $doctor] = smsClinic(['sms_enabled' => true, 'cancel_notice_hours' => 48]);
    $visit = smsVisit($shop, $doctor, '2026-12-15 11:00');
    $token = ManageLink::tokenFor($visit);

    $this->get("/c/{$token}")->assertInertia(fn ($page) => $page->where('visit.canCancel', false));
    $this->post("/c/{$token}/cancel")->assertSessionHasErrors('cancel');

    expect(inShop($shop, fn () => $visit->fresh()->status))->toBe(AppointmentStatus::Confirmed);
});

it('answers 404 for a wrong, tampered or expired link and never mixes shops', function () {
    [$shop, $doctor] = smsClinic();
    [$other, $otherDoctor] = smsClinic();
    $visit = smsVisit($shop, $doctor, '2026-12-16 11:00');
    $otherVisit = smsVisit($other, $otherDoctor, '2026-12-16 11:00');
    $token = ManageLink::tokenFor($visit);
    $otherToken = ManageLink::tokenFor($otherVisit);

    $this->get('/c/'.str_repeat('a', 10).substr($token, 10))->assertNotFound();
    $this->get('/c/'.substr($otherToken, 0, 10).substr($token, 10))->assertNotFound();
    $this->get('/c/zzz')->assertNotFound();
    $this->post('/c/'.str_repeat('0', 10).'1/cancel')->assertNotFound();
    $this->get("/c/{$token}")->assertOk()->assertInertia(fn ($page) => $page->where('clinic.name', $shop->name));

    $this->travelTo(CarbonImmutable::parse('2026-12-19 11:00', 'Asia/Tbilisi'));
    $this->get("/c/{$token}")->assertNotFound();
});
