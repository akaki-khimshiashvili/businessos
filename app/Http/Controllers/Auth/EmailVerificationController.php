<?php

namespace App\Http\Controllers\Auth;

use App\Enums\AuthCodePurpose;
use App\Enums\AuthEventType;
use App\Enums\CodeVerification;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\VerifyCodeRequest;
use App\Services\Account\SetupGuide;
use App\Services\Auth\AuthCodeService;
use App\Services\Auth\AuthEventLogger;
use App\Services\Auth\TrustedDeviceService;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Confirms a signed-in user's email with a 6-digit code (right after registering,
 * or after accepting a phone invite).
 */
class EmailVerificationController extends Controller
{
    public function show(Request $request, AuthCodeService $codes, AuthEventLogger $events): Response|RedirectResponse
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return redirect()->route(app(CurrentShop::class)->startRoute());
        }

        if (! $codes->hasActiveCode($user, AuthCodePurpose::VerifyEmail) && $codes->send($user, AuthCodePurpose::VerifyEmail) === 0) {
            $events->log(AuthEventType::EmailCodeSent, $user);
        }

        return Inertia::render('Auth/VerifyCode', [
            'mode' => 'verify-email',
            'email' => $user->email,
            'resendIn' => $codes->secondsUntilNextSend($user, AuthCodePurpose::VerifyEmail),
            'trustedDeviceDays' => config('businessos.auth.trusted_device_days'),
        ]);
    }

    public function store(VerifyCodeRequest $request, AuthCodeService $codes, TrustedDeviceService $devices, AuthEventLogger $events, SetupGuide $setupGuide): RedirectResponse
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return redirect()->route(app(CurrentShop::class)->startRoute());
        }

        $result = $codes->verify($user, AuthCodePurpose::VerifyEmail, $request->string('code')->toString());

        if ($result !== CodeVerification::Valid) {
            $events->log(AuthEventType::EmailCodeFailed, $user, null, ['result' => $result->name]);

            throw ValidationException::withMessages(['code' => LoginCodeController::codeError($result)]);
        }

        $user->forceFill(['email_verified_at' => now()])->save();
        $events->log(AuthEventType::EmailVerified, $user);

        if ($request->boolean('trust_device')) {
            $devices->trust($user, $request);
        }

        Inertia::flash('success', __('Email confirmed. Welcome to BusinessOS!'));

        // A new owner starts with the first steps of setting up the shop; invited staff go straight to work.
        return redirect()->route($setupGuide->landingRoute($user));
    }

    public function resend(Request $request, AuthCodeService $codes, AuthEventLogger $events): RedirectResponse
    {
        $user = $request->user();
        $wait = $codes->send($user, AuthCodePurpose::VerifyEmail);

        if ($wait > 0) {
            throw ValidationException::withMessages(['code' => __('You can request a new code in :seconds seconds.', ['seconds' => $wait])]);
        }

        $events->log(AuthEventType::EmailCodeSent, $user, null, ['resend' => true]);

        Inertia::flash('success', __('We sent a new code.'));

        return back();
    }
}
