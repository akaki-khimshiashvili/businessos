<?php

use App\Http\Middleware\RecordRequestMetrics;
use App\Models\ErrorEvent;
use App\Services\Health\ErrorRecorder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Website health: grouped errors, web traffic per minute, and the checks on the admin health page.
*/

it('groups the same error and reopens it when it happens again after being resolved', function () {
    $recorder = app(ErrorRecorder::class);
    $make = fn (): RuntimeException => new RuntimeException('Something broke');

    $first = $make();
    $recorder->record($first);
    $recorder->record($first);

    $error = ErrorEvent::query()->sole();
    expect($error->occurrences)->toBe(2)
        ->and($error->exception)->toBe(RuntimeException::class)
        ->and($error->file)->toBe('tests/Feature/Admin/HealthMonitorTest.php');

    $error->update(['resolved_at' => now()]);
    $recorder->record($first);

    expect($error->refresh()->resolved_at)->toBeNull()->and($error->occurrences)->toBe(3);
});

it('counts requests per minute with their speed and failures', function () {
    $middleware = new RecordRequestMetrics;
    $middleware->terminate(request(), response('ok'));
    $middleware->terminate(request(), response('fail', 500));
    $middleware->terminate(request(), response('missing', 404));

    $row = DB::table('request_metrics')->sole();
    expect((int) $row->requests)->toBe(3)
        ->and((int) $row->server_errors)->toBe(1)
        ->and((int) $row->client_errors)->toBe(1);
});

it('shows the admin the checks, traffic and errors, and resolves an error', function () {
    $admin = adminUser();
    app(ErrorRecorder::class)->record(new LogicException('Bad state'));
    $error = ErrorEvent::query()->sole();

    asAdmin($admin)->get('/admin/health')->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Health')
        ->where('checks.0.key', 'database')
        ->where('checks.0.status', 'ok')
        ->has('traffic.series', 24)
        ->has('errors', 1)
        ->where('errors.0.message', 'Bad state'));

    asAdmin($admin)->get("/admin/health/errors/{$error->id}")->assertInertia(fn (Assert $page) => $page
        ->component('Admin/ErrorShow')
        ->where('error.exception', LogicException::class));

    asAdmin($admin)->patch("/admin/health/errors/{$error->id}")->assertRedirect();
    expect($error->refresh()->resolved_at)->not->toBeNull();
});
