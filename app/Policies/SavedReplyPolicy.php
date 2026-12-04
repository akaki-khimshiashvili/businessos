<?php

namespace App\Policies;

use App\Enums\StaffPermission;
use App\Models\SavedReply;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

/**
 * Everyone who answers chats uses and writes the shop's saved replies; only the owner deletes them.
 */
class SavedReplyPolicy
{
    public function __construct(private CurrentShop $currentShop) {}

    public function viewAny(User $user): bool
    {
        return $this->currentShop->membership() !== null;
    }

    public function create(User $user): bool
    {
        return $this->currentShop->allows(StaffPermission::Chats);
    }

    public function update(User $user, SavedReply $savedReply): bool
    {
        return $this->create($user) && $savedReply->shop_id === $this->currentShop->id();
    }

    public function delete(User $user, SavedReply $savedReply): bool
    {
        return $this->currentShop->allows(StaffPermission::Chats) && $this->currentShop->allows(StaffPermission::Delete) && $savedReply->shop_id === $this->currentShop->id();
    }
}
