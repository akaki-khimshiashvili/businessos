<?php

namespace App\Http\Middleware;

use App\Enums\ShopRole;
use App\Enums\StaffPermission;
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
        // Changing visits: the policies and the doctor's switches (Team) decide what of it they may do.
        'appointments.slots', 'appointments.patients', 'appointments.store', 'appointments.update', 'appointments.cancel', 'appointments.holds.*',
        // Their own finances (the switch "Own finances"); the business's money screens stay closed.
        'money.mine',
        'my-schedule', 'doctors.hours', 'doctors.dates.store', 'doctors.schedule', 'doctors.profile', 'doctors.photo', 'doctors.exceptions.store', 'doctors.services', 'doctors.bookings',
        'notifications.*', 'greeting.seen', 'more', 'account', 'help.*',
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

        abort_if($this->currentShop->role() === ShopRole::Doctor && ! $this->doctorMayOpen($request), 403);

        return $next($request);
    }

    /**
     * A doctor's screens, and the chats too once the owner switched them on for that doctor.
     */
    private function doctorMayOpen(Request $request): bool
    {
        return $request->routeIs(...self::DOCTOR_ROUTES)
            || ($this->currentShop->allows(StaffPermission::Chats) && $request->routeIs('inbox.*', 'saved-replies.*', 'booking-chats.*'));
    }
}
