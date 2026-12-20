<?php

namespace App\Policies;

use App\Enums\ShopRole;
use App\Enums\StaffPermission;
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

    /**
     * The team books anything. A doctor books in their own calendar (the switch "Own visits"), and may open the
     * form to hand a visit over ("Hand visits to colleagues").
     */
    public function create(User $user): bool
    {
        return match ($this->currentShop->role()) {
            ShopRole::Owner, ShopRole::Staff => true,
            ShopRole::Doctor => ($this->currentShop->allows(StaffPermission::OwnVisits) || $this->currentShop->allows(StaffPermission::Handover))
                && Doctor::query()->where('user_id', $user->id)->exists(),
            default => false,
        };
    }

    /**
     * The team changes any visit; a doctor only their own, as far as their switches go (the controller checks which
     * part of a change needs which switch).
     */
    public function update(User $user, Appointment $appointment): bool
    {
        if ($appointment->shop_id !== $this->currentShop->id() || ! $this->create($user)) {
            return false;
        }

        return $this->currentShop->role() !== ShopRole::Doctor || $this->view($user, $appointment);
    }

    /** Status and visit note: the team, or the appointment's own doctor. */
    public function attend(User $user, Appointment $appointment): bool
    {
        return $this->view($user, $appointment);
    }
}
