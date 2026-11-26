<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Counts every web request per minute: how many, how long they took, how many failed. Written after the response is
 * sent (terminate), so visitors never wait for it. Feeds the admin health page.
 */
class RecordRequestMetrics
{
    /** A request slower than this (ms) counts as slow. */
    public const SLOW_MS = 1000;

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! (bool) config('businessos.health.record_requests') || $request->is('up')) {
            return;
        }

        $started = defined('LARAVEL_START') ? (float) LARAVEL_START : (float) $request->server('REQUEST_TIME_FLOAT', microtime(true));
        $ms = (int) round((microtime(true) - $started) * 1000);
        $status = $response->getStatusCode();

        try {
            DB::table('request_metrics')->upsert([
                'bucket' => now()->startOfMinute(),
                'requests' => 1,
                'server_errors' => $status >= 500 ? 1 : 0,
                'client_errors' => $status >= 400 && $status < 500 ? 1 : 0,
                'slow' => $ms >= self::SLOW_MS ? 1 : 0,
                'total_ms' => $ms,
                'max_ms' => $ms,
            ], ['bucket'], [
                'requests' => DB::raw('request_metrics.requests + excluded.requests'),
                'server_errors' => DB::raw('request_metrics.server_errors + excluded.server_errors'),
                'client_errors' => DB::raw('request_metrics.client_errors + excluded.client_errors'),
                'slow' => DB::raw('request_metrics.slow + excluded.slow'),
                'total_ms' => DB::raw('request_metrics.total_ms + excluded.total_ms'),
                'max_ms' => DB::raw('GREATEST(request_metrics.max_ms, excluded.max_ms)'),
            ]);
        } catch (Throwable) {
            // Metrics are a bonus: a failure here must not become an error page or a log flood.
        }
    }
}
