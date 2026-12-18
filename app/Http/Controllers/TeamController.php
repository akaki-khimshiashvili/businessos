<?php

namespace App\Http\Controllers;

use App\Enums\AuthEventType;
use App\Enums\StaffPermission;
use App\Http\Requests\Team\StoreInviteRequest;
use App\Http\Requests\Team\UpdateMemberPermissionsRequest;
use App\Models\Doctor;
use App\Models\Invite;
use App\Models\Shop;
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
                'permissions' => $member->permissionMap(),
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
                'role' => $invite->role->value,
                // Formatted here: browsers' Intl often lacks Georgian month names.
                'expiresOn' => $invite->expires_at->locale(app()->getLocale())->translatedFormat('j F'),
            ]);

        return Inertia::render('Team/Index', [
            'members' => $members,
            'invites' => $invites,
            'inviteTtlDays' => config('businessos.auth.invite_ttl_days'),
            'seats' => $this->seats($shop),
            'permissionList' => collect(StaffPermission::cases())
                // Ads is switched off for now, so its switch is not offered.
                ->reject(fn (StaffPermission $permission): bool => $permission === StaffPermission::Ads)
                ->filter(fn (StaffPermission $permission): bool => $permission->existsFor($shop))
                ->filter(fn (StaffPermission $permission): bool => $shop->isShop() || $permission->appliesToClinic() || ($shop->isResponder() && $permission === StaffPermission::Customers))
                ->map(fn (StaffPermission $permission): array => [
                    'key' => $permission->value,
                    'label' => __($permission->label()),
                    'description' => __($permission->description($shop->business_type)),
                    'area' => $permission->area(),
                    'default' => $permission->isOnByDefault(),
                ])->values(),
        ]);
    }

    public function storeInvite(StoreInviteRequest $request, InviteService $invites): RedirectResponse
    {
        ['url' => $url] = $invites->create(
            $this->currentShop->get(),
            $request->user(),
            $request->contactEmail(),
            null,
            permissions: $request->permissions(),
        );

        // The raw link exists only now; hand it to the owner once so they can share it.
        Inertia::flash('inviteUrl', $url);
        Inertia::flash('success', __('Invite sent to :email.', ['email' => $request->contactEmail()]));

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

    public function updatePermissions(UpdateMemberPermissionsRequest $request, ShopMember $member, AuthEventLogger $events): RedirectResponse
    {
        $member->update(['permissions' => $request->permissions()]);

        Inertia::flash('success', __('Access saved for :name.', ['name' => $member->user->name]));

        return back();
    }

    public function destroyMember(ShopMember $member, AuthEventLogger $events): RedirectResponse
    {
        Gate::authorize('delete', $member);

        // A doctor stays on the calendar; only their login goes.
        Doctor::query()->where('user_id', $member->user_id)->update(['user_id' => null]);
        $member->delete();
        $events->log(AuthEventType::MemberRemoved, auth()->user(), null, ['user_id' => $member->user_id]);

        Inertia::flash('success', __('Removed from the team.'));

        return back();
    }

    /**
     * The plan's team seats: how many, how many are taken, and the next plan up to suggest once they are all taken.
     *
     * @return array{limit: int|null, taken: int, plan: string, next: array{name: string, limit: int|null}|null}
     */
    private function seats(Shop $shop): array
    {
        $next = $shop->hasCustomPlan() ? null : $shop->plan()->next();

        return [
            'limit' => $shop->teamSeats(),
            'taken' => $shop->teamSeatsTaken(),
            'plan' => $shop->hasCustomPlan() ? __('Custom') : __($shop->plan()->label()),
            'next' => $next !== null ? ['name' => __($next->label()), 'limit' => $next->teamSeats()] : null,
        ];
    }
}
