<?php

use App\Enums\AppointmentStatus;
use App\Jobs\SendSmsMessage;
use App\Models\SmsMessage;
use App\Models\SmsUsage;
use App\Services\Sms\AppointmentSms;
use App\Services\Sms\AppointmentSmsText;
use App\Services\Sms\SmsProvider;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/AppointmentSmsTest.php';

it('deletes text messages older than 30 days and keeps newer ones', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic();
    $old = SmsMessage::factory()->create(['appointment_id' => smsVisit($shop, $doctor)->id, 'created_at' => now()->subDays(31)]);
    $recent = SmsMessage::factory()->create(['appointment_id' => smsVisit($shop, $doctor, '2026-12-17 11:00')->id, 'created_at' => now()->subDays(29)]);

    $this->artisan('model:prune', ['--model' => SmsMessage::class])->assertSuccessful();

    expect(SmsMessage::withoutGlobalScopes()->pluck('id')->all())->toBe([$recent->id])->and(SmsMessage::withoutGlobalScopes()->whereKey($old->id)->exists())->toBeFalse();
});

it('uses the retention period from the config', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic();
    config(['businessos.legal.retention.sms_days' => 7]);
    SmsMessage::factory()->create(['appointment_id' => smsVisit($shop, $doctor)->id, 'created_at' => now()->subDays(8)]);

    $this->artisan('model:prune', ['--model' => SmsMessage::class])->assertSuccessful();

    expect(SmsMessage::withoutGlobalScopes()->count())->toBe(0);
});

it('keeps the monthly counters right after the messages are pruned', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic();
    $perText = tellClient($shop, smsVisit($shop, $doctor))->segments;
    config(["businessos.plans.{$shop->plan()->value}.sms" => $perText * 2]);
    tellClient($shop, smsVisit($shop, $doctor, '2026-12-17 11:00'));

    SmsMessage::withoutGlobalScopes()->update(['created_at' => now()->subDays(45)]);
    $this->artisan('model:prune', ['--model' => SmsMessage::class])->assertSuccessful();

    $sms = app(AppointmentSms::class);
    expect(SmsMessage::withoutGlobalScopes()->count())->toBe(0)
        ->and($sms->usedThisMonth($shop))->toBe($perText * 2)
        ->and($sms->sentThisMonth())->toBe(2)
        ->and(tellClient($shop, smsVisit($shop, $doctor, '2026-12-18 11:00'))->status)->toBe('skipped_cap');
});

it('counts per shop and month in a table that holds no personal data', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic();

    $segments = tellClient($shop, smsVisit($shop, $doctor))->segments;
    $row = SmsUsage::query()->where('shop_id', $shop->id)->first();

    expect($row->month)->toBe('2026-12')->and($row->segments)->toBe($segments)->and($row->messages)->toBe(1)
        ->and(array_keys($row->getAttributes()))->not->toContain('phone')->not->toContain('text');
});

it('takes a message back out of the counters when it is not sent after all', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic();
    $visit = smsVisit($shop, $doctor);
    $message = tellClient($shop, $visit);

    inShop($shop, fn () => $visit->update(['status' => AppointmentStatus::Cancelled]));
    (new SendSmsMessage($message->id))->handle(app(SmsProvider::class), app(CurrentShop::class), app(AppointmentSmsText::class));

    expect(app(AppointmentSms::class)->usedThisMonth($shop))->toBe(0)->and(app(AppointmentSms::class)->sentThisMonth())->toBe(0);
});

it('does not keep the text once the message has gone out', function () {
    [$shop, $doctor] = smsClinic();

    $message = tellClient($shop, smsVisit($shop, $doctor));

    expect($message->refresh()->status)->toBe('sent')->and($message->text)->toBeNull()->and($message->phone)->toBe('995555123456');
});

it('does not resend a confirmation because an old message row is gone', function () {
    Bus::fake();
    [$shop, $doctor] = smsClinic();
    $visit = smsVisit($shop, $doctor);
    tellClient($shop, $visit);
    SmsMessage::withoutGlobalScopes()->update(['created_at' => now()->subDays(40)]);
    $this->artisan('model:prune', ['--model' => SmsMessage::class])->assertSuccessful();

    // Only a booking event sends anything, and a confirmation is made once, when the visit is confirmed.
    expect(SmsMessage::withoutGlobalScopes()->count())->toBe(0);
    Bus::assertDispatchedTimes(SendSmsMessage::class, 1);
});

it('shows the sheet cleanly when a visit has no text message rows any more', function () {
    [$owner, $shop] = bookingClinic(['sms_enabled' => true]);
    $visit = clinicVisit(clinicDoctor($shop), '2026-12-16 11:00');
    SmsMessage::factory()->create(['appointment_id' => $visit->id, 'shop_id' => $shop->id, 'created_at' => now()->subDays(31)]);
    $this->artisan('model:prune', ['--model' => SmsMessage::class])->assertSuccessful();

    $this->actingAs($owner)->getJson(route('appointments.show', $visit))->assertOk()->assertJsonPath('sms', null);
});

it('states the text message sub-processor and the 30-day retention in both languages', function () {
    config(['businessos.legal.retention.sms_days' => 30]);

    foreach (['en' => ['UBill', '<strong>30 days</strong>'], 'ka' => ['UBill', '<strong>30 დღის</strong>']] as $locale => $needles) {
        $this->withCookie('locale', $locale)->get('/privacy')->assertInertia(fn (Assert $page) => $page
            ->where('html', fn (string $html): bool => str_contains($html, $needles[0]) && str_contains($html, $needles[1])));
    }
});

it('schedules the daily clean-up that includes text messages', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('model:prune')->assertSuccessful();
});
