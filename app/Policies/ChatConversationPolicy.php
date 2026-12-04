<?php

namespace App\Policies;

use App\Enums\StaffPermission;
use App\Models\ChatConversation;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

/**
 * The whole team answers buyers; only the owner deletes chats.
 */
class ChatConversationPolicy
{
    public function __construct(private CurrentShop $currentShop) {}

    public function viewAny(User $user): bool
    {
        return $this->currentShop->allows(StaffPermission::Chats);
    }

    public function view(User $user, ChatConversation $conversation): bool
    {
        return $this->viewAny($user) && $conversation->shop_id === $this->currentShop->id();
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, ChatConversation $conversation): bool
    {
        return $this->view($user, $conversation);
    }

    public function delete(User $user, ChatConversation $conversation): bool
    {
        return $this->currentShop->allows(StaffPermission::Chats) && $this->currentShop->allows(StaffPermission::Delete) && $conversation->shop_id === $this->currentShop->id();
    }
}
