<?php

namespace App\Policies;

use App\Models\KnowledgeEntry;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

/**
 * Everyone on the team sees the clinic's AI knowledge; only the owner changes them.
 */
class KnowledgeEntryPolicy
{
    public function __construct(private CurrentShop $currentShop) {}

    public function viewAny(User $user): bool
    {
        return $this->currentShop->membership() !== null;
    }

    public function create(User $user): bool
    {
        return $this->currentShop->isOwner();
    }

    public function update(User $user, KnowledgeEntry $entry): bool
    {
        return $this->create($user) && $entry->shop_id === $this->currentShop->id();
    }

    public function delete(User $user, KnowledgeEntry $entry): bool
    {
        return $this->update($user, $entry);
    }
}
