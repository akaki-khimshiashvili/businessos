<?php

namespace App\Policies;

use App\Enums\StaffPermission;
use App\Models\Post;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

/**
 * Everyone in the shop writes and publishes its posts (often someone on the team does the social media); only the
 * owner removes them from the list.
 */
class PostPolicy
{
    public function __construct(private CurrentShop $currentShop) {}

    public function viewAny(User $user): bool
    {
        return $this->currentShop->allows(StaffPermission::Posts);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function deleteAny(User $user): bool
    {
        return $this->currentShop->allows(StaffPermission::Posts) && $this->currentShop->allows(StaffPermission::Delete);
    }

    public function delete(User $user, Post $post): bool
    {
        return $this->deleteAny($user) && $post->shop_id === $this->currentShop->id();
    }
}
