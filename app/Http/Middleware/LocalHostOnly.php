<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Developer-only endpoints (Boost's browser log collector) answer only when reached on this computer, never through
 * the dev tunnel or a public host.
 */
class LocalHostOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(in_array($request->getHost(), ['localhost', '127.0.0.1', '[::1]', '::1'], true), 404);

        return $next($request);
    }
}
