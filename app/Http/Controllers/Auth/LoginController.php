<?php

namespace App\Http\Controllers\Auth;

use App\Enums\AuthCodePurpose;
use App\Enums\AuthEventType;
use App\Enums\LoginOutcome;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\LogoutAllRequest;
use App\Services\Account\SetupGuide;
use App\Services\Auth\AuthCodeService;
use App\Services\Auth\AuthEventLogger;
use App\Services\Auth\LoginService;
use App\Services\Auth\PendingLogin;
use App\Services\Auth\SessionTerminator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    private const MAX_ATTEMPTS_PER_IDENTIFIER = 5;

    private const MAX_ATTEMPTS_PER_IP = 20;

    public function create(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function store(
        LoginRequest $request,
        LoginService $login,
        PendingLogin $pending,
        AuthCodeService $codes,
        AuthEventLogger $events,
        SetupGuide $setupGuide,
    ): RedirectResponse {
        $identifierKey = $request->throttleKey();
        $ipKey = 'login-ip:'.$request->ip();

        foreach ([[$identifierKey, self::MAX_ATTEMPTS_PER_IDENTIFIER], [$ipKey, self::MAX_ATTEMPTS_PER_IP]] as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $events->log(AuthEventType::LoginThrottled, null, $request->string('identifier')->toString());

                throw ValidationException::withMessages([
                    'identifier' => __('Too many attempts. Try again in :seconds seconds.', ['seconds' => RateLimiter::availableIn($key)]),
                ]);
            }
        }

        [$outcome, $user] = $login->attempt($request->string('identifier')->toString(), $request->string('password')->toString(), $request->ip());

        if ($outcome !== LoginOutcome::Success || $user === null) {
            RateLimiter::hit($identifierKey, 60);
            RateLimiter::hit($ipKey, 60);

            throw ValidationException::withMessages([
                'identifier' => $outcome === LoginOutcome::Locked
                    ? __('This account is temporarily locked after too many wrong passwords. Try again later or reset your password.')
                    : __('The email or password is incorrect.'),
            ]);
        }

        RateLimiter::clear($identifierKey);
        $remember = $request->boolean('remember');

        if ($pending->needsCode($user, $request)) {
            $pending->start($user, $remember, $request);

            if ($codes->send($user, AuthCodePurpose::Login) === 0) {
                $events->log(AuthEventType::LoginCodeSent, $user);
            }

            return redirect()->route('login.code');
        }

        $pending->complete($user, $remember, $request);

        return redirect()->intended(route($setupGuide->landingRoute($user)));
    }

    public function destroy(Request $request, AuthEventLogger $events): RedirectResponse
    {
        $user = $request->user();

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($user !== null) {
            $events->log(AuthEventType::Logout, $user);
        }

        return redirect()->route('login');
    }

    public function destroyAll(LogoutAllRequest $request, SessionTerminator $sessions, AuthEventLogger $events): RedirectResponse
    {
        $user = $request->user();

        $sessions->terminateAll($user);
        $events->log(AuthEventType::LogoutAllDevices, $user);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        Inertia::flash('success', __('You have been signed out on all devices.'));

        return redirect()->route('login');
    }
}
