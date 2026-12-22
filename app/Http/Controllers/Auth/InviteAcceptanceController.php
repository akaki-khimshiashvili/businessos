<?php

namespace App\Http\Controllers\Auth;

use App\Enums\AuthEventType;
use App\Enums\ShopRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\AcceptInviteRequest;
use App\Models\User;
use App\Services\Auth\AuthEventLogger;
use App\Services\Auth\InviteService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class InviteAcceptanceController extends Controller
{
    public function show(Request $request, string $token, InviteService $invites): Response
    {
        $invite = $invites->findUsable($token);

        if ($invite === null) {
            return Inertia::render('Invite/Invalid');
        }

        $user = $request->user();

        if ($user === null) {
            // If they choose "Log in" instead, bring them back here afterwards.
            $request->session()->put('url.intended', $request->url());
        }

        return Inertia::render('Invite/Accept', [
            'token' => $token,
            'shopName' => $invite->shop->name,
            'inviterName' => $invite->inviter->name,
            'email' => $invite->email,
            'phone' => $invite->phone,
            'role' => $invite->role->value,
            'businessType' => $invite->shop->business_type->value,
            'alreadyMember' => $user !== null && $user->memberships()->where('shop_id', $invite->shop_id)->exists(),
        ]);
    }

    public function store(AcceptInviteRequest $request, string $token, InviteService $invites, AuthEventLogger $events): RedirectResponse
    {
        $invite = $invites->findUsable($token);

        if ($invite === null) {
            throw ValidationException::withMessages(['invite' => __('This invite is no longer valid. Ask the shop owner for a new one.')]);
        }

        $user = $request->user();

        if ($user === null) {
            $user = DB::transaction(function () use ($request, $invite): User {
                $user = User::create([
                    ...$request->safe()->only(['name', 'email', 'phone', 'password']),
                    'locale' => app()->getLocale(),
                    'terms_accepted_at' => now(),
                    'terms_version' => (string) config('businessos.legal.version'),
                ]);

                // The invite link went to this exact address, so the address is proven.
                if ($invite->email !== null && $invite->email === $user->email) {
                    $user->forceFill(['email_verified_at' => now()])->save();
                }

                return $user;
            });

            $events->log(AuthEventType::Registered, $user, $user->email, ['via' => 'invite'], $invite->shop_id);

            Auth::guard('web')->login($user);
            $request->session()->regenerate();
        }

        if (! $invites->accept($invite, $user)) {
            throw ValidationException::withMessages(['invite' => __('This invite is no longer valid. Ask the shop owner for a new one.')]);
        }

        $request->session()->put('current_shop_id', $invite->shop_id);
        Inertia::flash('success', __('Welcome to :shop!', ['shop' => $invite->shop->name]));

        $start = match (true) {
            // A new specialist starts by setting up their profile; a doctor who was already on the list goes home.
            $invite->shop->hasBookings() && $invite->role === ShopRole::Doctor && $invite->doctor_id === null => 'my-schedule',
            $invite->shop->hasBookings() && $invite->role === ShopRole::Doctor => 'home',
            $invite->shop->hasBookings() => 'calendar.index',
            $invite->shop->isResponder() => 'inbox.index',
            default => 'orders.index',
        };

        return redirect()->route($user->hasVerifiedEmail() ? $start : 'verification.notice');
    }
}
