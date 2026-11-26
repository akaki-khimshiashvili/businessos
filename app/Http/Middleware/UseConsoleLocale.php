<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin console is in English, whatever language the person uses in their shop (dates like "5 minutes ago" and
 * validation messages included). Runs after SetLocale, so it wins.
 */
class UseConsoleLocale
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale('en');
        Carbon::setLocale('en');

        return $next($request);
    }
}
