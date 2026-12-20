<?php

namespace App\Policies;

use App\Enums\ShopRole;
use App\Models\Doctor;
use App\Models\TimeOff;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

/**
 * Doctors report their own time off; reception (operators) any doctor's and closes the whole clinic, like the owner.
 */
class TimeOffPolicy
{
    public function __construct(private CurrentShop $currentShop) {}

    public function create(User $user, ?int $doctorId = null): bool
    {
        return match ($this->currentShop->role()) {
            ShopRole::Owner => true,
            ShopRole::Staff => true,
            ShopRole::Doctor => $doctorId !== null && Doctor::query()->whereKey($doctorId)->where('user_id', $user->id)->exists(),
            default => false,
        };
    }

    public function delete(User $user, TimeOff $timeOff): bool
    {
        return $timeOff->shop_id === $this->currentShop->id() && $this->create($user, $timeOff->doctor_id);
    }
}
