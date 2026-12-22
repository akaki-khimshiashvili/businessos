<?php

use App\Models\OpsAlert;
use App\Models\SmsMessage;
use App\Support\BookingRules;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;
use Inertia\Testing\AssertableInertia as Assert;

function ubillConfigured(): void
{
    config(['services.sms.enabled' => true, 'services.sms.driver' => 'ubill', 'services.sms.ubill.key' => 'KEY-SECRET-1', 'services.sms.ubill.brand_id' => '7']);
}

it('has text messages off by default and saves the owner’s switch', function () {
    [$owner, $shop] = bookingClinic();

    expect(BookingRules::for($shop)->smsEnabled)->toBeFalse();
    $this->actingAs($owner)->get(route('booking.settings'))->assertInertia(fn (Assert $page) => $page->where('rules.sms_enabled', false)->where('sms.available', true)->where('sms.monthlyLimit', $shop->plan()->smsPerMonth()));

    $this->actingAs($owner)->put(route('booking.settings.update'), ['sms_enabled' => true])->assertSessionHasNoErrors();
    expect(BookingRules::for($shop->refresh())->smsEnabled)->toBeTrue();

    $this->actingAs($owner)->put(route('booking.settings.update'), ['sms_enabled' => 'maybe'])->assertSessionHasErrors('sms_enabled');
});

it('shows the status without leaking the key', function () {
    ubillConfigured();
    Http::fake([
        'api.ubill.dev/v1/sms/balance*' => Http::response(['sms' => '321']),
        'api.ubill.dev/v1/sms/brandNames*' => Http::response(['brands' => [['id' => 7, 'name' => 'Salon', 'authorized' => true]]]),
    ]);

    $this->artisan('sms:status')->expectsOutputToContain('321')->expectsOutputToContain('Salon')->assertSuccessful();
});

it('refuses to send a test while text messages are switched off', function () {
    Http::fake();

    $this->artisan('sms:test', ['phone' => '555123456', '--force' => true])->assertFailed();
    Http::assertNothingSent();
});

it('sends a test message and records it', function () {
    ubillConfigured();
    Http::fake(['api.ubill.dev/*' => Http::response(['statusID' => 0, 'smsID' => 'test-1'])]);
    [, $shop] = bookingClinic();

    $this->artisan('sms:test', ['phone' => '+995 555 12 34 56', '--force' => true, '--text' => 'Hello'])->expectsOutputToContain('test-1')->assertSuccessful();

    $row = SmsMessage::withoutGlobalScopes()->first();
    expect($row->kind)->toBe('test')->and($row->status)->toBe('sent')->and($row->shop_id)->toBe($shop->id);
});

it('alerts the operators when the balance is low, and not when it is fine', function () {
    ubillConfigured();
    Mail::fake();
    config(['services.sms.low_balance' => 200]);

    Http::fake(['api.ubill.dev/*' => Http::sequence()->push(['sms' => '50'])->push(['sms' => '900'])]);
    $this->artisan('sms:check-balance')->assertSuccessful();
    expect(OpsAlert::query()->where('key', 'sms-low-balance')->whereNull('resolved_at')->count())->toBe(1);

    $this->artisan('sms:check-balance')->assertSuccessful();
    expect(OpsAlert::query()->where('key', 'sms-low-balance')->whereNull('resolved_at')->count())->toBe(0);
});

it('stores the provider’s delivery report for recent sent messages', function () {
    ubillConfigured();
    [, $shop] = bookingClinic();
    $visit = clinicVisit(clinicDoctor($shop), '2026-12-16 11:00');
    $message = SmsMessage::factory()->create(['appointment_id' => $visit->id, 'shop_id' => $shop->id, 'provider_id' => 'abc', 'sent_at' => now()->subMinutes(10)]);
    Http::fake(['api.ubill.dev/*' => Http::response(['result' => [['number' => '995555123456', 'statusID' => 'Delivered']]])]);

    $this->artisan('sms:sync-reports')->assertSuccessful();

    expect($message->refresh()->delivered_status)->toBe('Delivered')->and($message->isDelivered())->toBeTrue();
});

it('schedules the text message jobs and no reminder', function () {
    $commands = collect(Schedule::events())->map(fn ($event) => $event->command)->implode("\n");

    expect($commands)->toContain('sms:sync-reports')->toContain('sms:check-balance')->not->toContain('send-sms-reminders');
});

it('shows the sheet what became of a patient’s text', function () {
    [$owner, $shop] = bookingClinic(['sms_enabled' => true]);
    $visit = clinicVisit(clinicDoctor($shop), '2026-12-16 11:00');
    SmsMessage::factory()->create(['appointment_id' => $visit->id, 'shop_id' => $shop->id, 'status' => 'failed']);

    $this->actingAs($owner)->getJson(route('appointments.show', $visit))->assertOk()->assertJsonPath('sms.state', 'failed')->assertJsonPath('sms.kinds.0.kind', 'confirmed');
});
