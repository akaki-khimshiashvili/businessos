<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Services\Auth\LoginService;
use App\Services\Auth\PasswordResetService;
use App\Support\Turnstile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PasswordResetController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/ForgotPassword', ['turnstile' => ['siteKey' => Turnstile::siteKey()]]);
    }

    /**
     * Always answers the same way, so the form cannot be used to discover accounts.
     */
    public function store(ForgotPasswordRequest $request, LoginService $login, PasswordResetService $resets): RedirectResponse
    {
        $identifier = $request->string('identifier')->toString();
        $key = 'password-reset:'.sha1(mb_strtolower(trim($identifier)).'|'.$request->ip());

        if (RateLimiter::tooManyAttempts($key, 3)) {
            throw ValidationException::withMessages([
                'identifier' => __('Too many attempts. Try again in :seconds seconds.', ['seconds' => RateLimiter::availableIn($key)]),
            ]);
        }

        Turnstile::require($request);

        RateLimiter::hit($key, 15 * 60);

        $resets->request($login->findUser($identifier), $identifier, $request->ip());

        Inertia::flash('success', __('If an account matches, we have emailed a reset link to its address.'));

        return back();
    }

    public function edit(string $token, PasswordResetService $resets): Response
    {
        return Inertia::render('Auth/ResetPassword', [
            'token' => $token,
            'valid' => $resets->findUsable($token) !== null,
        ]);
    }

    public function update(ResetPasswordRequest $request, string $token, PasswordResetService $resets): RedirectResponse
    {
        $user = $resets->reset($token, $request->string('password')->toString());

        if ($user === null) {
            throw ValidationException::withMessages([
                'password' => __('This reset link is invalid or has expired. Request a new one.'),
            ]);
        }

        Inertia::flash('success', __('Password changed. You can log in now.'));

        return redirect()->route('login');
    }
}
