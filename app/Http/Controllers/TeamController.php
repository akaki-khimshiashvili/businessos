<?php

namespace App\Http\Controllers;

use App\Enums\AuthEventType;
use App\Enums\ShopRole;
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
use App\Services\Booking\ScheduleReview;
use App\Services\Chat\ChatClaims;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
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
            'permissionList' => StaffPermission::listFor($shop, doctors: false),
            // A clinic's doctors have their own few switches: their visits, handing visits over, chats.
            'doctorPermissionList' => $shop->hasBookings() ? StaffPermission::listFor($shop, doctors: true) : [],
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

    public function updatePermissions(UpdateMemberPermissionsRequest $request, ShopMember $member, AuthEventLogger $events, ChatClaims $claims): RedirectResponse
    {
        $member->update(['permissions' => $request->permissions()]);

        if (! $member->allows(StaffPermission::Chats)) {
            $claims->releaseAll($this->currentShop->get(), $member->user_id);
        }

        Inertia::flash('success', __('Access saved for :name.', ['name' => $member->user->name]));

        return back();
    }

    public function destroyMember(ShopMember $member, AuthEventLogger $events, ScheduleReview $review, ChatClaims $claims): RedirectResponse
    {
        Gate::authorize('delete', $member);

        DB::transaction(function () use ($member): void {
            // A specialist who leaves the team is switched off, with their history kept; their login goes in every case.
            Doctor::query()->where('user_id', $member->user_id)->update([
                'user_id' => null,
                ...($member->role === ShopRole::Doctor ? ['is_active' => false] : []),
            ]);
            $member->delete();
        });
        $claims->releaseAll($this->currentShop->get(), $member->user_id);
        // Their coming visits are flagged for the reassignment plan, as when a specialist is deactivated.
        if ($member->role === ShopRole::Doctor && $this->currentShop->get()->hasBookings()) {
            $review->run(auth()->user());
        }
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
