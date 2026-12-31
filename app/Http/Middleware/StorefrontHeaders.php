<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers for the public shop website routes, which are outside the web group. The sites hosted here share the
 * signed-in app's address, so their pages get a content policy; everything else (JSON, photos, the clinic catalog's HTML)
 * is only data for other pages and may do nothing when opened on its own. Pages are kept out of other sites' frames.
 */
class StorefrontHeaders
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        if (str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        }

        if (! $request->routeIs('storefront.local')) {
            // An uploaded photo or a piece of HTML opened directly: no scripts, no requests, no access to the app's address.
            $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'self'; sandbox");
        } elseif (! app()->isLocal()) {
            // The Vite dev server injects scripts from another origin, so the page policy only applies outside local dev.
            $response->headers->set('Content-Security-Policy', $this->pagePolicy($nonce));
        }

        return $response;
    }

    /**
     * Only our own scripts run. Clinic sites may use a Google font, and their booking form shows the Turnstile captcha.
     */
    private function pagePolicy(string $nonce): string
    {
        $turnstile = 'https://challenges.cloudflare.com';

        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}' {$turnstile}",
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com",
            "img-src 'self' data: blob:",
            "font-src 'self' https://fonts.gstatic.com",
            "connect-src 'self' {$turnstile}",
            "frame-src {$turnstile}",
            "frame-ancestors 'self'",
            "base-uri 'self'",
            "form-action 'self'",
            "object-src 'none'",
        ]);
    }
}
