<?php

namespace App\Http\Controllers;

use App\Services\Health\HealthMonitor;
use Illuminate\Http\JsonResponse;

/**
 * For an outside uptime monitor (UptimeRobot, Better Stack…): 200 when every check passes, 503 when one fails. The
 * outside monitor is what notices the cases the site cannot report itself: the server down, or the scheduler (which
 * runs the alerts) stopped. Behind a secret token (HEALTH_STATUS_TOKEN); without one set, the URL does not exist.
 */
class StatusController extends Controller
{
    public function __invoke(string $token, HealthMonitor $health): JsonResponse
    {
        $expected = (string) config('businessos.health.status_token');
        abort_if($expected === '' || ! hash_equals($expected, $token), 404);

        $checks = $health->checks();
        $overall = HealthMonitor::overall($checks);

        return response()->json([
            'status' => $overall,
            'checks' => collect($checks)->mapWithKeys(fn (array $check): array => [$check['key'] => $check['status']]),
            'time' => now()->toIso8601String(),
        ], $overall === 'fail' ? 503 : 200)->header('Cache-Control', 'no-store');
    }
}
