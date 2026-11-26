<?php

use App\Logging\DatabaseLogHandler;
use App\Models\AppLog;
use App\Models\ErrorEvent;
use App\Services\Health\ErrorRecorder;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use Monolog\Level;
use Monolog\Logger;
use Psr\Log\LoggerInterface;

/*
| Log lines in the database for the console's Logs page: request id, secrets masked, filters.
*/

/**
 * The "database" log channel, as configured.
 */
function databaseLog(): LoggerInterface
{
    return Log::channel('database');
}

it('stores log lines with the request id, and masks secrets in their context', function () {
    Context::add('request_id', 'req-123');

    databaseLog()->warning('Flitt answered slowly', ['seconds' => 9, 'password' => 'hunter2', 'nested' => ['access_token' => 'abc', 'shop' => 'Nino']]);
    databaseLog()->debug('Too chatty to keep');

    $line = AppLog::query()->sole();
    expect($line->level)->toBe(Level::Warning->value)
        ->and($line->level_name)->toBe('warning')
        ->and($line->message)->toBe('Flitt answered slowly')
        ->and($line->request_id)->toBe('req-123')
        ->and($line->context)->toEqual(['seconds' => 9, 'password' => '[hidden]', 'nested' => ['access_token' => '[hidden]', 'shop' => 'Nino']]);
});

it('summarizes exceptions in the context instead of storing objects', function () {
    databaseLog()->error('Renewal failed', ['exception' => new RuntimeException('Card declined')]);

    expect(AppLog::query()->sole()->context['exception'])->toMatchArray(['exception' => RuntimeException::class, 'message' => 'Card declined']);
});

it('tags every response and error with the request id', function () {
    $response = $this->get('/login');
    $id = $response->headers->get('X-Request-Id');
    expect($id)->toBeString()->not->toBe('');

    Context::add('request_id', 'req-err');
    app(ErrorRecorder::class)->record(new LogicException('Broken'));

    expect(ErrorEvent::query()->sole()->request_id)->toBe('req-err');
});

it('lets the admin filter logs by level, text and request', function () {
    databaseLog()->info('Order 15 created');
    databaseLog()->error('Meta webhook failed');
    Context::add('request_id', 'req-9');
    databaseLog()->info('Inside one request');

    $admin = adminUser();

    asAdmin($admin)->get('/admin/logs')->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Logs')
        ->has('logs.data', 3)
        ->where('counts.error', 1));

    asAdmin($admin)->get('/admin/logs?level=error')->assertInertia(fn (Assert $page) => $page->has('logs.data', 1)->where('logs.data.0.message', 'Meta webhook failed'));
    asAdmin($admin)->get('/admin/logs?q=order')->assertInertia(fn (Assert $page) => $page->has('logs.data', 1));
    asAdmin($admin)->get('/admin/logs?request=req-9')->assertInertia(fn (Assert $page) => $page->has('logs.data', 1)->where('logs.data.0.requestId', 'req-9'));
});

it('forgets log lines after the retention period', function () {
    databaseLog()->info('Old line');
    AppLog::query()->update(['created_at' => now()->subDays(15)]);
    databaseLog()->info('New line');

    $this->artisan('model:prune', ['--model' => [AppLog::class]]);

    expect(AppLog::query()->pluck('message')->all())->toBe(['New line']);
});

it('never breaks the request when logs cannot be written', function () {
    $handler = new DatabaseLogHandler(connection: 'missing-connection');
    $logger = new Logger('test', [$handler]);

    $logger->error('This goes nowhere');

    expect(AppLog::query()->count())->toBe(0);
});
