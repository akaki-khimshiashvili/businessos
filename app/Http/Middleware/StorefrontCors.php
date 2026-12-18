<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For the JSON endpoints clinic websites call from their own domain: answers every request as JSON (validation errors
 * are never a redirect) and puts the CORS headers on every response, errors and throttling included, so the page's
 * script can read why a request failed.
 */
class StorefrontCors
{
    public const HEADERS = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
        'Access-Control-Allow-Headers' => 'Accept, Content-Type, X-Requested-With',
        'Access-Control-Max-Age' => '86400',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');

        $response = $request->isMethod('OPTIONS') ? response()->noContent() : $next($request);

        foreach (self::HEADERS as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }
}
