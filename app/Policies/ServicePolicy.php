<?php

namespace App\Policies;

use App\Models\Service;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

/**
 * Everyone on the team sees the clinic's services; only the owner changes them.
 */
class ServicePolicy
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

    public function update(User $user, Service $service): bool
    {
        return $this->create($user) && $service->shop_id === $this->currentShop->id();
    }

    public function delete(User $user, Service $service): bool
    {
        return $this->update($user, $service);
    }
}
