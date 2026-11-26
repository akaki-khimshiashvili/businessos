<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin console needs its own sign-in (the "admin" guard, see AdminLoginController), by a user who is still an
 * admin, active within the last config('businessos.admin.idle_minutes') minutes. Otherwise: back to the console's
 * sign-in page.
 */
class EnsureAdmin
{
    public const LAST_ACTIVITY = 'admin_login.last_activity';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('admin');
        $user = $guard->user();
        $lastActivity = (int) $request->session()->get(self::LAST_ACTIVITY, 0);
        $idleSeconds = (int) config('businessos.admin.idle_minutes') * 60;

        if (! $user instanceof User || ! $user->is_admin || now()->getTimestamp() - $lastActivity > $idleSeconds) {
            if ($user !== null) {
                $guard->logout();
                $request->session()->forget(self::LAST_ACTIVITY);
                $request->session()->flash('admin_status', 'You were signed out after a while without activity.');
            }

            return redirect()->guest(route('admin.login'));
        }

        $request->session()->put(self::LAST_ACTIVITY, now()->getTimestamp());

        return $next($request);
    }
}
