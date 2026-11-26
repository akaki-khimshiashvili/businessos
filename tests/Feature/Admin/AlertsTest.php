<?php

use App\Enums\Billing\SubscriptionStatus;
use App\Mail\OpsAlertMail;
use App\Models\ErrorEvent;
use App\Models\OpsAlert;
use App\Models\Subscription;
use App\Notifications\BillingNotification;
use App\Services\Billing\FlittClient;
use App\Services\Health\Alerter;
use App\Services\Health\ErrorRecorder;
use App\Services\Health\HealthMonitor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Operators hear about problems: email (and Telegram), the console's Alerts list, and a log line, without floods.
*/

beforeEach(function () {
    Mail::fake();
});

it('emails every admin once per problem, reminds while it keeps happening, and says when it is resolved', function () {
    $admin = adminUser();
    config(['businessos.alerts.emails' => ['oncall@example.com']]);
    $alerter = app(Alerter::class);

    $alerter->raise('health.queue', 'critical', 'Queue worker: no worker seen', 'Start php artisan queue:work.');
    $alerter->raise('health.queue', 'critical', 'Queue worker: no worker seen');

    Mail::assertSent(OpsAlertMail::class, 2); // one alert, two recipients
    Mail::assertSent(OpsAlertMail::class, fn (OpsAlertMail $mail) => $mail->hasTo($admin->email) && $mail->envelope()->subject === '[CRITICAL] Queue worker: no worker seen');
    expect(OpsAlert::query()->sole()->occurrences)->toBe(2);

    $this->travel(61)->minutes();
    $alerter->raise('health.queue', 'critical', 'Queue worker: no worker seen');
    Mail::assertSent(OpsAlertMail::class, fn (OpsAlertMail $mail) => str_starts_with($mail->envelope()->subject, 'Still happening:'));

    $alerter->resolve('health.queue');
    Mail::assertSent(OpsAlertMail::class, fn (OpsAlertMail $mail) => str_starts_with($mail->envelope()->subject, 'Resolved:'));
    expect(OpsAlert::query()->sole()->resolved_at)->not->toBeNull();
});

it('also sends to Telegram when it is set up', function () {
    adminUser();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    config(['services.telegram.bot_token' => '123:abc', 'services.telegram.alert_chat_id' => '-100']);

    app(Alerter::class)->raise('billing.flitt_signature', 'critical', 'Bad signature');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/bot123:abc/sendMessage') && $request['chat_id'] === '-100' && str_contains($request['text'], 'Bad signature'));
});

it('stops sending after the hourly cap, with one note saying so', function () {
    adminUser();
    config(['businessos.alerts.max_per_hour' => 2]);

    foreach (range(1, 5) as $number) {
        app(Alerter::class)->raise("error.{$number}", 'error', "Error {$number}");
    }

    Mail::assertSent(OpsAlertMail::class, 3);
    Mail::assertSent(OpsAlertMail::class, fn (OpsAlertMail $mail) => str_contains($mail->envelope()->subject, 'More than 2 alerts this hour'));
    expect(OpsAlert::query()->count())->toBe(5);
});

it('alerts about a new kind of error, and resolving the error resolves the alert', function () {
    $admin = adminUser();

    app(ErrorRecorder::class)->record(new RuntimeException('Payment page crashed'));

    $alert = OpsAlert::query()->sole();
    expect($alert->level)->toBe('error')
        ->and($alert->title)->toBe('RuntimeException: Payment page crashed');
    Mail::assertSent(OpsAlertMail::class, 1);

    asAdmin($admin)->patch('/admin/health/errors/'.ErrorEvent::query()->sole()->id)->assertRedirect();
    expect($alert->refresh()->resolved_at)->not->toBeNull();
});

it('watches the health checks every few minutes and alerts on what fails', function () {
    adminUser();
    Cache::forget(HealthMonitor::SCHEDULER_HEARTBEAT);

    $this->artisan('health:watch')->assertSuccessful();
    expect(OpsAlert::query()->where('key', 'health.scheduler')->whereNull('resolved_at')->exists())->toBeTrue();

    Cache::forever(HealthMonitor::SCHEDULER_HEARTBEAT, now()->getTimestamp());
    $this->artisan('health:watch');
    expect(OpsAlert::query()->where('key', 'health.scheduler')->whereNull('resolved_at')->exists())->toBeFalse();
});

it('alerts when many requests fail', function () {
    adminUser();
    DB::table('request_metrics')->insert(['bucket' => now()->startOfMinute(), 'requests' => 40, 'server_errors' => 10, 'total_ms' => 4000, 'max_ms' => 300]);

    $this->artisan('health:watch');

    expect(OpsAlert::query()->where('key', 'health.error_rate')->value('level'))->toBe('critical');
});

it('answers an outside uptime monitor only with the right token', function () {
    config(['businessos.health.status_token' => 'secret-token']);

    $this->get('/status/wrong')->assertNotFound();
    Cache::forget(HealthMonitor::SCHEDULER_HEARTBEAT);
    $this->get('/status/secret-token')->assertStatus(503)->assertJsonPath('checks.scheduler', 'fail');

    Cache::forever(HealthMonitor::SCHEDULER_HEARTBEAT, now()->getTimestamp());
    Cache::forever(HealthMonitor::QUEUE_HEARTBEAT, now()->getTimestamp());
    config(['businessos.health.status_token' => 'secret-token', 'services.flitt.merchant_id' => '1549901', 'services.flitt.secret_key' => 'test']);
    $this->get('/status/secret-token')->assertJsonMissing(['status' => 'fail']);
});

it('tells the owner and the operators when a renewal is declined, and when the AI stops', function () {
    Notification::fake();
    adminUser();
    config(['services.flitt.merchant_id' => '1549901', 'services.flitt.secret_key' => 'test', 'app.url' => 'https://example.test']);
    Http::fake(fn (Request $request) => Http::response(['response' => tap([
        'order_id' => $request['request']['order_id'], 'order_status' => 'declined', 'response_status' => 'success',
        'amount' => (string) $request['request']['amount'], 'currency' => 'GEL', 'response_description' => 'Insufficient funds',
    ], function (array &$fields): void {
        $fields['signature'] = app(FlittClient::class)->sign($fields);
    })]));

    [$owner, $shop] = ownerWithShop();
    $subscription = Subscription::factory()->for($shop)->create(['current_period_ends_at' => now()->addHours(20)]);

    $this->artisan('billing:renew');

    Notification::assertSentTo($owner, BillingNotification::class, fn (BillingNotification $notification) => $notification->toArray($owner)['stage'] === 'declined');
    expect(OpsAlert::query()->where('key', "billing.declined.{$shop->id}")->value('body'))->toContain('Insufficient funds');

    $this->travel(21)->hours();
    $this->artisan('billing:renew');
    $this->artisan('billing:renew');

    Notification::assertSentToTimes($owner, BillingNotification::class, 2);
    expect(OpsAlert::query()->where('key', "billing.lapsed.{$shop->id}")->exists())->toBeTrue()
        ->and($subscription->refresh()->status)->toBe(SubscriptionStatus::PastDue);
});

it('alerts about repeated failed console sign-ins', function () {
    $admin = adminUser();

    foreach (range(1, 5) as $attempt) {
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'wrong']);
    }

    expect(OpsAlert::query()->where('key', 'security.admin_login')->value('level'))->toBe('critical');
});

it('shows alerts and the security log in the console, and sends a test alert', function () {
    $admin = adminUser();
    app(Alerter::class)->raise('health.disk', 'critical', 'Disk: 2% free');
    $this->post('/admin/login', ['email' => $admin->email, 'password' => 'wrong']);

    asAdmin($admin)->get('/admin/alerts')->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Alerts')
        ->has('alerts', 1)
        ->where('alerts.0.title', 'Disk: 2% free')
        ->where('delivery.emails', [$admin->email]));

    asAdmin($admin)->get('/admin/security?problems=1')->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Security')
        ->where('events.data.0.type', 'admin_login_failed'));

    asAdmin($admin)->patch('/admin/alerts/'.OpsAlert::query()->sole()->id)->assertRedirect();
    expect(OpsAlert::query()->sole()->resolved_by)->toBe($admin->email);

    asAdmin($admin)->post('/admin/alerts/test')->assertRedirect();
    Mail::assertSent(OpsAlertMail::class, fn (OpsAlertMail $mail) => str_contains($mail->envelope()->subject, 'Test alert'));
});
