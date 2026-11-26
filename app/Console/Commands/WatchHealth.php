<?php

namespace App\Console\Commands;

use App\Services\Health\Alerter;
use App\Services\Health\HealthMonitor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Every few minutes (scheduler): runs the health checks and the traffic numbers, alerts the operators about what broke
 * and tells them when it works again. Runs inside the scheduler, not the queue, so a dead queue is still reported.
 * A dead scheduler or server cannot report itself: the /status/{token} URL is for an outside uptime monitor.
 */
#[Signature('health:watch')]
#[Description('Check the site and alert the operators about problems')]
class WatchHealth extends Command
{
    /** Checks that alert by themselves elsewhere (each error) or are only advice (missing keys, settings). */
    private const NOT_ALERTED = ['errors', 'ai', 'meta', 'config'];

    /** Requests in the window before error-rate and speed alerts mean anything. */
    private const MIN_REQUESTS = 20;

    public function handle(HealthMonitor $health, Alerter $alerter): int
    {
        $failing = 0;

        foreach ($health->checks() as $check) {
            if (in_array($check['key'], self::NOT_ALERTED, true)) {
                continue;
            }

            if ($check['status'] === 'fail') {
                $failing++;
                $alerter->raise("health.{$check['key']}", in_array($check['key'], ['database', 'queue', 'disk'], true) ? 'critical' : 'error',
                    "{$check['label']}: {$check['detail']}", $check['hint'], remindAfterMinutes: 120);
            } else {
                $alerter->resolve("health.{$check['key']}");
            }
        }

        $this->watchTraffic($alerter);

        $this->components->info($failing === 0 ? 'All checks pass.' : "{$failing} checks failing: operators alerted.");

        return self::SUCCESS;
    }

    /**
     * The last 15 minutes: many server errors, or very slow pages.
     */
    private function watchTraffic(Alerter $alerter): void
    {
        $window = DB::table('request_metrics')->where('bucket', '>=', now()->subMinutes(15))
            ->selectRaw('coalesce(sum(requests), 0) as requests, coalesce(sum(server_errors), 0) as errors, coalesce(sum(total_ms), 0) as total_ms')
            ->first();

        $requests = (int) ($window->requests ?? 0);
        $errorRate = $requests > 0 ? (int) $window->errors / $requests * 100 : 0;
        $averageMs = $requests > 0 ? (int) round((int) $window->total_ms / $requests) : 0;

        if ($requests >= self::MIN_REQUESTS && $errorRate >= (float) config('businessos.alerts.error_rate_percent')) {
            $alerter->raise('health.error_rate', 'critical', sprintf('%.1f%% of requests failed in the last 15 minutes', $errorRate),
                "{$window->errors} of {$requests} requests answered with a server error. See Health → errors and Logs.", remindAfterMinutes: 60);
        } else {
            $alerter->resolve('health.error_rate');
        }

        if ($requests >= self::MIN_REQUESTS && $averageMs >= (int) config('businessos.alerts.slow_average_ms')) {
            $alerter->raise('health.slow', 'warning', "Pages are slow: {$averageMs} ms on average in the last 15 minutes",
                'Check the database and server load (Health), and the slow requests in Logs.', remindAfterMinutes: 120);
        } else {
            $alerter->resolve('health.slow');
        }
    }
}
