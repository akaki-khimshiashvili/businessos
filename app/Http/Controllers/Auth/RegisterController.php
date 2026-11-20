<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Services\Auth\RegistrationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class RegisterController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Register');
    }

    public function store(RegisterRequest $request, RegistrationService $registration): RedirectResponse
    {
        ['user' => $user, 'shop' => $shop] = $registration->registerOwner([
            ...$request->safe()->only(['name', 'email', 'phone', 'password', 'shop_name']),
            'locale' => app()->getLocale(),
        ]);

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('current_shop_id', $shop->id);

        return redirect()->route('verification.notice');
    }
}
