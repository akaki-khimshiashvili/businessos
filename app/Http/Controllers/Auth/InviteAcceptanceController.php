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
    /** Session: the invite whose emailed link was opened in this browser. */
    private const PROVEN = 'invite_email_proven';

    public function show(Request $request, string $token, InviteService $invites): Response
    {
        $invite = $invites->findUsable($token);

        if ($invite === null) {
            return Inertia::render('Invite/Invalid');
        }

        if (hash_equals(InviteService::emailProof($token), (string) $request->string('proof'))) {
            $request->session()->put(self::PROVEN, $invite->id);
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
            // The invite went to another address than the signed-in person's (an owner opening it in their own browser).
            'forAnotherEmail' => $user !== null && $invite->email !== null && $invite->email !== mb_strtolower($user->email),
            'alreadyMember' => $user !== null && $user->memberships()->where('shop_id', $invite->shop_id)->exists(),
        ]);
    }

    /**
     * Signs the current person out of this browser and opens the invite again, so the invited one can create their own
     * account (with their own password) or log in.
     */
    public function switchAccount(Request $request, string $token, InviteService $invites, AuthEventLogger $events): RedirectResponse
    {
        $user = $request->user();

        // A dead link signs nobody out.
        if ($user !== null && $invites->findUsable($token) !== null) {
            Auth::guard('web')->logout();
            $proven = $request->session()->get(self::PROVEN);
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $request->session()->put(self::PROVEN, $proven);
            $events->log(AuthEventType::Logout, $user);
        }

        return redirect()->route('invites.show', $token);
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

                // They opened the link mailed to this exact address, so the address is proven. The inviter's copy of the link
                // proves nothing: whoever uses it gets a code by email.
                if ($invite->email !== null && $invite->email === $user->email && $request->session()->get(self::PROVEN) === $invite->id) {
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
