<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AuthCodePurpose;
use App\Enums\AuthEventType;
use App\Enums\CodeVerification;
use App\Enums\LoginOutcome;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAdmin;
use App\Models\AuthEvent;
use App\Models\User;
use App\Services\Auth\AuthCodeService;
use App\Services\Auth\AuthEventLogger;
use App\Services\Auth\LoginService;
use App\Services\Health\Alerter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Signing in to the admin console: its own page and its own session (the "admin" guard), separate from the shop app.
 *
 * 1. Email and password (the same account and lockout as the shop app; only admins get past this step, and everyone
 *    else sees the same "wrong email or password" so the step does not reveal who is an admin).
 * 2. A one-time code emailed every time: there are no trusted devices for the console.
 *
 * Signing out of the console does not sign the person out of their shop, and the other way round.
 */
class AdminLoginController extends Controller
{
    private const PENDING = 'admin_login.pending';

    /** A started sign-in must be finished with its code within this time. */
    private const PENDING_MINUTES = 10;

    public function __construct(private AuthEventLogger $events) {}

    public function create(): Response
    {
        return Inertia::render('Admin/Login', ['status' => session('admin_status')]);
    }

    public function store(Request $request, LoginService $login, AuthCodeService $codes): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:128'],
        ]);

        [$outcome, $user] = $login->attempt($credentials['email'], $credentials['password'], $request->ip());

        if ($outcome === LoginOutcome::Locked) {
            throw ValidationException::withMessages(['email' => __('Too many wrong attempts. Try again in :minutes minutes.', ['minutes' => config('businessos.auth.lockout_minutes')])]);
        }

        if ($outcome !== LoginOutcome::Success || $user === null || ! $user->is_admin) {
            $this->events->log(AuthEventType::AdminLoginFailed, $user, $credentials['email'], ['reason' => $user !== null && $outcome === LoginOutcome::Success ? 'not_admin' : 'credentials']);
            $this->watchFailures($request);

            throw ValidationException::withMessages(['email' => 'Wrong email or password.']);
        }

        $request->session()->put(self::PENDING, ['user_id' => $user->id, 'expires_at' => now()->addMinutes(self::PENDING_MINUTES)->getTimestamp()]);
        $codes->send($user, AuthCodePurpose::AdminLogin);

        return redirect()->route('admin.login.code');
    }

    public function code(Request $request, AuthCodeService $codes): Response|RedirectResponse
    {
        $user = $this->pendingUser($request);

        if ($user === null) {
            return redirect()->route('admin.login');
        }

        return Inertia::render('Admin/LoginCode', [
            'email' => $user->email,
            'resendIn' => $codes->secondsUntilNextSend($user, AuthCodePurpose::AdminLogin),
        ]);
    }

    public function verify(Request $request, AuthCodeService $codes): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:12']]);
        $user = $this->pendingUser($request);

        if ($user === null) {
            return redirect()->route('admin.login')->with('admin_status', 'That sign-in took too long. Please start again.');
        }

        $result = $codes->verify($user, AuthCodePurpose::AdminLogin, $request->string('code')->toString());

        if ($result !== CodeVerification::Valid) {
            $this->events->log(AuthEventType::AdminLoginFailed, $user, $user->email, ['reason' => 'code_'.strtolower($result->name)]);
            $this->watchFailures($request);

            if ($result === CodeVerification::TooManyAttempts || $result === CodeVerification::Expired) {
                $request->session()->forget(self::PENDING);

                return redirect()->route('admin.login')->with('admin_status', 'That code can no longer be used. Please sign in again.');
            }

            throw ValidationException::withMessages(['code' => 'That code is not right.']);
        }

        $request->session()->forget(self::PENDING);
        Auth::guard('admin')->login($user);
        // A new session id for the new privilege; the shop app's sign-in in the same browser is kept.
        $request->session()->regenerate();
        $request->session()->put(EnsureAdmin::LAST_ACTIVITY, now()->getTimestamp());
        $this->events->log(AuthEventType::AdminLoginSucceeded, $user, $user->email);

        return redirect()->intended(route('admin.overview'));
    }

    public function resend(Request $request, AuthCodeService $codes): RedirectResponse
    {
        $user = $this->pendingUser($request);

        if ($user === null) {
            return redirect()->route('admin.login');
        }

        $wait = $codes->send($user, AuthCodePurpose::AdminLogin);

        if ($wait > 0) {
            throw ValidationException::withMessages(['code' => "Wait {$wait} seconds before asking for a new code."]);
        }

        Inertia::flash('success', 'A new code is on its way.');

        return back();
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = Auth::guard('admin')->user();
        Auth::guard('admin')->logout();
        $request->session()->forget(EnsureAdmin::LAST_ACTIVITY);
        $request->session()->regenerateToken();

        if ($user instanceof User) {
            $this->events->log(AuthEventType::AdminLogout, $user, $user->email);
        }

        return redirect()->route('admin.login')->with('admin_status', 'You are signed out of the admin console.');
    }

    /**
     * Many wrong console passwords or codes in a short time: someone may be trying to get in.
     */
    private function watchFailures(Request $request): void
    {
        $recent = AuthEvent::query()->where('type', AuthEventType::AdminLoginFailed)->where('created_at', '>=', now()->subMinutes(15))->count();

        if ($recent >= (int) config('businessos.alerts.admin_login_failures')) {
            app(Alerter::class)->raise('security.admin_login', 'critical', "{$recent} failed console sign-ins in 15 minutes",
                'Someone may be trying to get into the admin console. See Security in the console for who and from where.', ['last_ip' => $request->ip()], remindAfterMinutes: 30);
        }
    }

    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::PENDING);

        if (! is_array($pending) || (int) ($pending['expires_at'] ?? 0) < now()->getTimestamp()) {
            return null;
        }

        $user = User::query()->find((int) ($pending['user_id'] ?? 0));

        return $user !== null && $user->is_admin ? $user : null;
    }
}
