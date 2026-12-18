<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Delivery service pages and actions exist only while the delivery services feature is switched on (config/features.php).
 */
class EnsureDeliveryServicesEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('features.delivery_services'), 404);

        return $next($request);
    }
}
