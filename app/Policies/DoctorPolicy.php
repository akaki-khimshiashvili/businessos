<?php

namespace App\Policies;

use App\Models\Doctor;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

/**
 * Doctors, their weekly hours, services and logins are the owner's alone.
 */
class DoctorPolicy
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

    public function update(User $user, Doctor $doctor): bool
    {
        return $this->currentShop->isOwner() && $doctor->shop_id === $this->currentShop->id();
    }

    public function delete(User $user, Doctor $doctor): bool
    {
        return $this->update($user, $doctor);
    }
}
