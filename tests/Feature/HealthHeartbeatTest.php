<?php

use App\Services\Health\HealthMonitor;
use Illuminate\Support\Facades\Cache;

/**
 * @return array{status: string, detail: string}
 */
function healthCheck(string $key): array
{
    return collect(app(HealthMonitor::class)->checks())->firstWhere('key', $key);
}

it('reads a heartbeat the Redis cache hands back as a string', function () {
    Cache::forever(HealthMonitor::SCHEDULER_HEARTBEAT, (string) now()->getTimestamp());

    expect(healthCheck('scheduler')['status'])->toBe('ok');
});

it('says the scheduler never ran when no heartbeat was recorded', function () {
    Cache::forget(HealthMonitor::SCHEDULER_HEARTBEAT);

    expect(healthCheck('scheduler'))->toMatchArray(['status' => 'fail', 'detail' => 'Never ran']);
});

it('only warns when payments are not configured yet', function () {
    config(['services.flitt.merchant_id' => '', 'services.flitt.secret_key' => '']);

    expect(healthCheck('payments')['status'])->toBe('warn');
});
