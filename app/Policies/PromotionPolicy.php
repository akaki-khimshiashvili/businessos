<?php

namespace App\Policies;

use App\Enums\StaffPermission;
use App\Models\Promotion;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

/**
 * The whole team sees the shop's sales (they quote prices to buyers); only the owner decides them.
 */
class PromotionPolicy
{
    public function __construct(private CurrentShop $currentShop) {}

    public function viewAny(User $user): bool
    {
        return $this->currentShop->membership() !== null;
    }

    public function create(User $user): bool
    {
        return $this->currentShop->allows(StaffPermission::Sales);
    }

    public function update(User $user, Promotion $promotion): bool
    {
        return $this->create($user) && $promotion->shop_id === $this->currentShop->id();
    }

    public function delete(User $user, Promotion $promotion): bool
    {
        return $this->update($user, $promotion);
    }
}
