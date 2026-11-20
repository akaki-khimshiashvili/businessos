<?php

namespace App\Policies;

use App\Models\Invite;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

class InvitePolicy
{
    public function __construct(private CurrentShop $currentShop) {}

    public function viewAny(User $user): bool
    {
        return $this->currentShop->isOwner();
    }

    public function create(User $user): bool
    {
        return $this->currentShop->isOwner();
    }

    public function delete(User $user, Invite $invite): bool
    {
        return $this->currentShop->isOwner() && $invite->shop_id === $this->currentShop->id();
    }
}
