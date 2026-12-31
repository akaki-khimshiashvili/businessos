<?php

namespace App\Services\Auth;

use App\Enums\AuthEventType;
use App\Enums\ShopRole;
use App\Mail\InviteMail;
use App\Models\Doctor;
use App\Models\Invite;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\User;
use App\Support\Terms;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InviteService
{
    public function __construct(private AuthEventLogger $events) {}

    /**
     * Creates an invite for the current shop. The raw link is returned once and never stored.
     *
     * Email invites are mailed. Phone invites are not texted: the owner shares the link
     * themselves (WhatsApp, Viber…), so no SMS provider is involved in auth.
     *
     * @return array{invite: Invite, url: string}
     */
    public function create(Shop $shop, User $inviter, ?string $email, ?string $phone, ShopRole $role = ShopRole::Staff, ?array $permissions = null, ?int $doctorId = null): array
    {
        $token = Str::random(48);

        $invite = Cache::lock('invite:'.$shop->id.':'.($email !== null ? mb_strtolower($email) : $phone), 10)->block(5, function () use ($shop, $inviter, $email, $phone, $role, $permissions, $doctorId, $token): Invite {
            // A double tap sends one invite: the same person was invited a moment ago.
            $justSent = Invite::query()
                ->where('shop_id', $shop->id)
                ->where('created_at', '>=', now()->subSeconds(10))
                ->when($email !== null, fn ($query) => $query->where('email', mb_strtolower($email)), fn ($query) => $query->where('phone', $phone))
                ->exists();

            if ($justSent) {
                throw ValidationException::withMessages(['email' => __('This invite was just sent.')]);
            }

            // The seat check and the invite happen under the shop's seat lock, so parallel invites cannot pass the limit.
            return $shop->underSeatLock(function () use ($shop, $inviter, $email, $phone, $role, $permissions, $doctorId, $token): Invite {
                if ($role !== ShopRole::Doctor && ! $shop->hasFreeTeamSeat()) {
                    throw ValidationException::withMessages(['email' => __(':plan allows :count people besides you. Choose a bigger plan to invite more.', [
                        'plan' => __($shop->plan()->label()),
                        'count' => (int) $shop->teamSeats(),
                    ])]);
                }

                // A new specialist takes a doctor seat once they join, so active doctors and open specialist invites share the plan's seats.
                if ($role === ShopRole::Doctor && $doctorId === null && ! $this->hasFreeSpecialistSeat($shop)) {
                    throw ValidationException::withMessages(['plan' => Terms::forShop($shop)->t('Your plan allows :count doctors. Choose a bigger plan to add more.', ['count' => (int) $shop->doctorSeats()])]);
                }

                return Invite::create([
                    'shop_id' => $shop->id,
                    'invited_by' => $inviter->id,
                    'email' => $email !== null ? mb_strtolower($email) : null,
                    'phone' => $phone,
                    'role' => $role,
                    'doctor_id' => $doctorId,
                    // What they may do once they join (null: the defaults).
                    'permissions' => $permissions,
                    'token_hash' => hash('sha256', $token),
                    'expires_at' => now()->addDays(config('businessos.auth.invite_ttl_days')),
                ]);
            });
        });

        $url = route('invites.show', $token);

        if ($invite->email !== null) {
            Mail::to($invite->email)->locale($inviter->locale)->queue(new InviteMail(route('invites.show', ['token' => $token, 'proof' => self::emailProof($token)]), $shop->name, $inviter->name));
        }

        $this->events->log(AuthEventType::InviteCreated, $inviter, $invite->email ?? $invite->phone, ['invite_id' => $invite->id, 'role' => $role->value], $shop->id);

        return ['invite' => $invite, 'url' => $url];
    }

    /**
     * Only the emailed link carries this, never the one shown to the inviter: opening it proves the address is theirs.
     */
    public static function emailProof(string $token): string
    {
        return hash_hmac('sha256', 'invite-email:'.$token, (string) config('app.key'));
    }

    /**
     * Looks an invite up by its raw token. Runs outside the tenant scope on purpose:
     * the person accepting is not a member of the shop yet.
     */
    public function findUsable(string $token): ?Invite
    {
        $invite = Invite::withoutGlobalScope(ShopScope::class)
            ->with(['shop', 'inviter'])
            ->where('token_hash', hash('sha256', $token))
            ->first();

        return $invite?->isUsable() ? $invite : null;
    }

    /**
     * Adds the user to the invite's shop and marks the invite used. Returns false if it was used meanwhile.
     */
    public function accept(Invite $invite, User $user): bool
    {
        $accepted = DB::transaction(function () use ($invite, $user): bool {
            $locked = Invite::withoutGlobalScope(ShopScope::class)->lockForUpdate()->find($invite->id);

            if ($locked === null || ! $locked->isUsable()) {
                return false;
            }

            $member = $locked->shop->addMember($user, $locked->role);

            // The access the owner chose when inviting (a person already on the team keeps theirs).
            if ($member->wasRecentlyCreated && $locked->permissions !== null) {
                $member->update(['permissions' => $locked->permissions]);
            }
            // A doctor's login: the doctor is this person from now on (unless they already are another doctor here).
            if ($locked->doctor_id !== null) {
                $doctors = Doctor::withoutGlobalScope(ShopScope::class)->where('shop_id', $locked->shop_id);

                if (! (clone $doctors)->where('user_id', $user->id)->exists()) {
                    $doctors->whereKey($locked->doctor_id)->whereNull('user_id')->update(['user_id' => $user->id]);
                }
            }

            // A specialist's invite: the specialist is this person from now on, with no services or hours yet.
            if ($locked->role === ShopRole::Doctor && $locked->doctor_id === null) {
                $this->createSpecialist($locked->shop, $user);
            }

            $locked->forceFill(['accepted_at' => now(), 'accepted_by' => $user->id])->save();

            return true;
        });

        if ($accepted) {
            $this->events->log(AuthEventType::InviteAccepted, $user, null, ['invite_id' => $invite->id], $invite->shop_id);
        }

        return $accepted;
    }

    /**
     * Creates the specialist record of a person who joined through a specialist invite (once per person and shop).
     * When the plan's doctor seats are all taken by now, they still join, but their record waits switched off.
     */
    private function createSpecialist(Shop $shop, User $user): void
    {
        $doctors = Doctor::withoutGlobalScope(ShopScope::class)->where('shop_id', $shop->id);

        if ((clone $doctors)->where('user_id', $user->id)->exists()) {
            return;
        }

        $shop->underSeatLock(function () use ($shop, $user, $doctors): void {
            Doctor::withoutGlobalScope(ShopScope::class)->create([
                'shop_id' => $shop->id,
                'user_id' => $user->id,
                'name' => $user->name,
                'color' => Doctor::COLORS[(clone $doctors)->count() % count(Doctor::COLORS)],
                'position' => (int) (clone $doctors)->max('position') + 1,
                'is_active' => $shop->hasFreeDoctorSeat(),
            ]);
        });
    }

    /**
     * Whether a new specialist fits the plan: active doctors plus open specialist invites stay under the doctor seats.
     */
    private function hasFreeSpecialistSeat(Shop $shop): bool
    {
        $seats = $shop->doctorSeats();

        if ($seats === null) {
            return true;
        }

        $open = Invite::withoutGlobalScope(ShopScope::class)->where('shop_id', $shop->id)->pending()->where('role', ShopRole::Doctor)->whereNull('doctor_id')->count();

        return $shop->activeDoctorCount() + $open < $seats;
    }
}
