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
use App\Services\Auth\PendingLogin;
use App\Services\Auth\TrustedDeviceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Second step of login: the 6-digit code emailed after a correct password.
 */
class LoginCodeController extends Controller
{
    public function create(Request $request, PendingLogin $pending, AuthCodeService $codes): Response|RedirectResponse
    {
        $current = $pending->current($request);

        if ($current === null) {
            return redirect()->route('login');
        }

        return Inertia::render('Auth/VerifyCode', [
            'mode' => 'login',
            'email' => self::maskEmail($current['user']->email),
            'resendIn' => $codes->secondsUntilNextSend($current['user'], AuthCodePurpose::Login),
            'trustedDeviceDays' => config('businessos.auth.trusted_device_days'),
        ]);
    }

    public function store(
        VerifyCodeRequest $request,
        PendingLogin $pending,
        AuthCodeService $codes,
        TrustedDeviceService $devices,
        AuthEventLogger $events,
        SetupGuide $setupGuide,
    ): RedirectResponse {
        $current = $pending->current($request);

        if ($current === null) {
            return redirect()->route('login');
        }

        $user = $current['user'];
        $result = $codes->verify($user, AuthCodePurpose::Login, $request->string('code')->toString());

        if ($result !== CodeVerification::Valid) {
            $events->log(AuthEventType::LoginCodeFailed, $user, null, ['result' => $result->name]);

            throw ValidationException::withMessages(['code' => self::codeError($result)]);
        }

        if (! $user->hasVerifiedEmail()) {
            $user->forceFill(['email_verified_at' => now()])->save();
            $events->log(AuthEventType::EmailVerified, $user);
        }

        if ($request->boolean('trust_device')) {
            $devices->trust($user, $request);
        }

        $pending->complete($user, $current['remember'], $request);

        return redirect()->intended(route($setupGuide->landingRoute($user)));
    }

    public function resend(Request $request, PendingLogin $pending, AuthCodeService $codes, AuthEventLogger $events): RedirectResponse
    {
        $current = $pending->current($request);

        if ($current === null) {
            return redirect()->route('login');
        }

        $wait = $codes->send($current['user'], AuthCodePurpose::Login);

        if ($wait > 0) {
            throw ValidationException::withMessages(['code' => __('You can request a new code in :seconds seconds.', ['seconds' => $wait])]);
        }

        $events->log(AuthEventType::LoginCodeSent, $current['user'], null, ['resend' => true]);

        Inertia::flash('success', __('We sent a new code.'));

        return back();
    }

    public static function codeError(CodeVerification $result): string
    {
        return match ($result) {
            CodeVerification::Expired => __('This code has expired. Request a new one.'),
            CodeVerification::TooManyAttempts => __('Too many wrong codes. Request a new one.'),
            CodeVerification::Missing => __('Request a new code.'),
            default => __('That code is not right. Check the email and try again.'),
        };
    }

    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $visible = Str::substr($local, 0, min(2, Str::length($local)));

        return $visible.str_repeat('•', max(1, Str::length($local) - Str::length($visible))).'@'.$domain;
    }
}
