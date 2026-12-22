<?php

namespace App\Http\Controllers\Auth;

use App\Enums\AppointmentKind;
use App\Enums\BusinessType;
use App\Enums\Plan;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Services\Auth\RegistrationService;
use App\Support\Countries;
use App\Support\Turnstile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RegisterController extends Controller
{
    public function create(Request $request): Response
    {
        // What the free trial gives, said under the title.
        return Inertia::render('Auth/Register', [
            // "?type=responder" (links from the landing pages) starts with that type chosen. Clinics are offered outside production only.
            'businessType' => (collect(BusinessType::signupChoices())->first(fn (BusinessType $type): bool => $type->value === $request->string('type')->toString()) ?? BusinessType::Shop)->value,
            'signupTypes' => array_map(fn (BusinessType $type): string => $type->value, BusinessType::signupChoices()),
            'appointmentKinds' => array_map(fn (AppointmentKind $kind): array => ['value' => $kind->value, 'label' => __($kind->label())], AppointmentKind::choices()),
            'countries' => Countries::options(app()->getLocale()),
            'turnstile' => ['siteKey' => Turnstile::siteKey()],
            'trial' => [
                'plan' => __(Plan::trialFor(BusinessType::Shop)->label()),
                'clinicPlan' => __(Plan::trialFor(BusinessType::Clinic)->label()),
                'appointmentsPlan' => __(Plan::trialFor(BusinessType::Appointments)->label()),
                'responderPlan' => __(Plan::trialFor(BusinessType::Responder)->label()),
                'days' => (int) config('businessos.billing.trial.days'),
                'aiReplies' => (int) config('businessos.billing.trial.ai_replies'),
            ],
        ]);
    }

    public function store(RegisterRequest $request, RegistrationService $registration): RedirectResponse
    {
        // The sign-in code goes to whatever address was typed: one address gets only a few sign-ups an hour, from anywhere.
        $emailKey = 'register-email:'.sha1(mb_strtolower(trim($request->string('email')->toString())));

        if (RateLimiter::tooManyAttempts($emailKey, (int) config('throttle.register.per_hour_per_email'))) {
            throw ValidationException::withMessages(['email' => __('Too many attempts. Please try again later.')]);
        }

        Turnstile::require($request);

        RateLimiter::hit($emailKey, 3600);

        ['user' => $user, 'shop' => $shop] = $registration->registerOwner([
            ...$request->safe()->only(['name', 'email', 'phone', 'password', 'shop_name', 'country', 'currency', 'business_type', 'appointment_kind']),
            'locale' => app()->getLocale(),
        ]);

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('current_shop_id', $shop->id);

        return redirect()->route('verification.notice');
    }
}
