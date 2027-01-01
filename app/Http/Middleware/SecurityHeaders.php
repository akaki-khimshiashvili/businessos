<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    /** Where Meta keeps the photos and videos of the connected accounts' posts, shown on the Posts page. */
    private const META_MEDIA = 'https://*.fbcdn.net https://*.cdninstagram.com';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // The website preview is shown inside the Website page (same site); nothing else may be framed.
        $framable = $request->routeIs('website.preview', 'clinic-website.preview');
        $response->headers->set('X-Frame-Options', $framable ? 'SAMEORIGIN' : 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');

        // The Vite dev server injects scripts from another origin, so the strict policy only applies outside local dev.
        if (! app()->isLocal()) {
            // Only the clinic Studio and its preview load the web fonts a clinic site may choose (the published site is not ours).
            $clinicFonts = $request->routeIs('clinic-website.studio', 'clinic-website.preview');

            // Only the public booking page and the sign-up and password-reset forms show the Cloudflare Turnstile captcha (its script, frame and check request).
            $turnstile = $request->routeIs('book.show', 'register', 'password.request') ? ' https://challenges.cloudflare.com' : '';

            // The app moves between pages without reloading, so the policy of the first page must allow what Posts shows.
            // The clinic site preview is not one of the app's own pages.
            $metaMedia = $request->routeIs('clinic-website.preview') ? '' : ' '.self::META_MEDIA;

            $response->headers->set('Content-Security-Policy', implode('; ', [
                "default-src 'self'",
                // The clinic site preview is a finished page with its own inline script and styles.
                $request->routeIs('clinic-website.preview') ? "script-src 'self' 'unsafe-inline'" : "script-src 'self' 'nonce-{$nonce}'{$turnstile}",
                $clinicFonts ? "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com" : "style-src 'self' 'unsafe-inline'",
                "img-src 'self' data: blob:{$metaMedia}",
                "media-src 'self' blob:{$metaMedia}",
                $clinicFonts ? "font-src 'self' https://fonts.gstatic.com" : "font-src 'self'",
                "connect-src 'self'{$turnstile}",
                $turnstile === '' ? "frame-src 'self'" : "frame-src 'self'{$turnstile}",
                $framable ? "frame-ancestors 'self'" : "frame-ancestors 'none'",
                "base-uri 'self'",
                "form-action 'self'",
                "object-src 'none'",
            ]));
        }

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
