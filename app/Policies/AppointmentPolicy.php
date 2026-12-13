<?php

namespace App\Policies;

use App\Enums\ShopRole;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

/**
 * The owner and reception manage every appointment; a doctor sees their own and marks how they went.
 */
class AppointmentPolicy
{
    public function __construct(private CurrentShop $currentShop) {}

    public function viewAny(User $user): bool
    {
        return $this->currentShop->membership() !== null;
    }

    public function view(User $user, Appointment $appointment): bool
    {
        if ($this->currentShop->role() !== ShopRole::Doctor) {
            return $appointment->shop_id === $this->currentShop->id();
        }

        return Doctor::query()->whereKey($appointment->doctor_id)->where('user_id', $user->id)->exists();
    }

    public function create(User $user): bool
    {
        return in_array($this->currentShop->role(), [ShopRole::Owner, ShopRole::Staff], true);
    }

    public function update(User $user, Appointment $appointment): bool
    {
        return $this->create($user) && $appointment->shop_id === $this->currentShop->id();
    }

    /** Status and visit note: the team, or the appointment's own doctor. */
    public function attend(User $user, Appointment $appointment): bool
    {
        return $this->view($user, $appointment);
    }
}
