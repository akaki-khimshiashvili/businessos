<?php

namespace App\Services\Auth;

use App\Enums\AuthEventType;
use App\Enums\ShopRole;
use App\Mail\InviteMail;
use App\Models\Invite;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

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
    public function create(Shop $shop, User $inviter, ?string $email, ?string $phone, ShopRole $role = ShopRole::Staff, ?array $permissions = null): array
    {
        $token = Str::random(48);

        $invite = Invite::create([
            'shop_id' => $shop->id,
            'invited_by' => $inviter->id,
            'email' => $email !== null ? mb_strtolower($email) : null,
            'phone' => $phone,
            'role' => $role,
            // What they may do once they join (null: the defaults).
            'permissions' => $permissions,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDays(config('businessos.auth.invite_ttl_days')),
        ]);

        $url = route('invites.show', $token);

        if ($invite->email !== null) {
            Mail::to($invite->email)->locale($inviter->locale)->queue(new InviteMail($url, $shop->name, $inviter->name));
        }

        $this->events->log(AuthEventType::InviteCreated, $inviter, $invite->email ?? $invite->phone, ['invite_id' => $invite->id, 'role' => $role->value], $shop->id);

        return ['invite' => $invite, 'url' => $url];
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
            $locked->forceFill(['accepted_at' => now(), 'accepted_by' => $user->id])->save();

            return true;
        });

        if ($accepted) {
            $this->events->log(AuthEventType::InviteAccepted, $user, null, ['invite_id' => $invite->id], $invite->shop_id);
        }

        return $accepted;
    }
}
