<?php

namespace App\Http\Middleware;

use App\Enums\ShopRole;
use App\Support\Tenancy\CurrentShop;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureShopMember
{
    /**
     * Everything a clinic's doctor may open. A list of what is allowed, so a new screen is closed to them until it is
     * added here.
     */
    private const DOCTOR_ROUTES = [
        'home', 'calendar.index', 'appointments.show', 'appointments.status', 'appointments.note', 'time-off.store', 'time-off.destroy',
        'my-schedule', 'doctors.hours', 'doctors.dates.store', 'doctors.schedule', 'doctors.profile', 'doctors.photo', 'doctors.exceptions.store', 'doctors.services', 'doctors.bookings',
        'notifications.*', 'more', 'account', 'help.*',
    ];

    public function __construct(private CurrentShop $currentShop) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->currentShop->check()) {
            return redirect()->route('no-shop');
        }

        abort_if($this->currentShop->role() === ShopRole::Doctor && ! $request->routeIs(...self::DOCTOR_ROUTES), 403);

        return $next($request);
    }
}
