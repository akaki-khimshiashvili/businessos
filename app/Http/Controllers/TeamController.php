<?php

namespace App\Http\Controllers;

use App\Enums\AuthEventType;
use App\Http\Requests\Team\StoreInviteRequest;
use App\Models\Invite;
use App\Models\ShopMember;
use App\Services\Auth\AuthEventLogger;
use App\Services\Auth\InviteService;
use App\Services\Auth\PhoneNormalizer;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class TeamController extends Controller
{
    public function __construct(private CurrentShop $currentShop) {}

    public function index(): Response
    {
        Gate::authorize('viewAny', Invite::class);

        $shop = $this->currentShop->get();

        $members = $shop->members()
            ->with('user:id,name,email,phone')
            ->orderBy('id')
            ->get()
            ->map(fn (ShopMember $member): array => [
                'id' => $member->id,
                'name' => $member->user->name,
                'email' => $member->user->email,
                'phone' => PhoneNormalizer::format($member->user->phone),
                'role' => $member->role->value,
                'joinedAt' => $member->created_at?->toIso8601String(),
                'isYou' => $member->user_id === auth()->id(),
            ]);

        $invites = Invite::query()
            ->pending()
            ->latest()
            ->limit(50)
            ->get()
            ->map(fn (Invite $invite): array => [
                'id' => $invite->id,
                'contact' => $invite->email ?? PhoneNormalizer::format($invite->phone),
                'channel' => $invite->email !== null ? 'email' : 'phone',
                // Formatted here: browsers' Intl often lacks Georgian month names.
                'expiresOn' => $invite->expires_at->locale(app()->getLocale())->translatedFormat('j F'),
            ]);

        return Inertia::render('Team/Index', [
            'members' => $members,
            'invites' => $invites,
            'inviteTtlDays' => config('businessos.auth.invite_ttl_days'),
        ]);
    }

    public function storeInvite(StoreInviteRequest $request, InviteService $invites): RedirectResponse
    {
        ['url' => $url] = $invites->create(
            $this->currentShop->get(),
            $request->user(),
            $request->contactEmail(),
            $request->contactPhone(),
        );

        // The raw link exists only now; hand it to the owner once so they can share it.
        Inertia::flash('inviteUrl', $url);
        Inertia::flash('success', $request->contactEmail() !== null
            ? __('Invite sent to :email.', ['email' => $request->contactEmail()])
            : __('Invite link created. Share it on WhatsApp or Viber.'));

        return back();
    }

    public function destroyInvite(Invite $invite, AuthEventLogger $events): RedirectResponse
    {
        Gate::authorize('delete', $invite);

        $invite->forceFill(['revoked_at' => now()])->save();
        $events->log(AuthEventType::InviteRevoked, auth()->user(), null, ['invite_id' => $invite->id]);

        Inertia::flash('success', __('Invite cancelled.'));

        return back();
    }

    public function destroyMember(ShopMember $member, AuthEventLogger $events): RedirectResponse
    {
        Gate::authorize('delete', $member);

        $member->delete();
        $events->log(AuthEventType::MemberRemoved, auth()->user(), null, ['user_id' => $member->user_id]);

        Inertia::flash('success', __('Removed from the team.'));

        return back();
    }
}
