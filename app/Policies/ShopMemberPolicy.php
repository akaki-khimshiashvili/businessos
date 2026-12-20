<?php

namespace App\Policies;

use App\Enums\ShopRole;
use App\Models\ShopMember;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

class ShopMemberPolicy
{
    public function __construct(private CurrentShop $currentShop) {}

    /**
     * Owners choose what each staff member or doctor may do; an owner's own access is never switched.
     */
    public function update(User $user, ShopMember $member): bool
    {
        return $this->delete($user, $member) && in_array($member->role, [ShopRole::Staff, ShopRole::Doctor], true);
    }

    /**
     * Owners can remove staff of their own shop, never themselves or another owner.
     */
    public function delete(User $user, ShopMember $member): bool
    {
        return $this->currentShop->isOwner()
            && $member->shop_id === $this->currentShop->id()
            && $member->user_id !== $user->id
            && $member->role !== ShopRole::Owner;
    }
}
