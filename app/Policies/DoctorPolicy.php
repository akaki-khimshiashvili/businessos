<?php

namespace App\Policies;

use App\Enums\ShopRole;
use App\Enums\StaffPermission;
use App\Models\Doctor;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

/**
 * Everyone on the clinic's front desk may look at the doctors; changing a doctor's profile, services and hours is the
 * owner's, or reception's once the owner switched on "Doctors and services". Adding and removing doctors and their
 * logins stay the owner's alone. A doctor with a login manages their own calendar, profile and services.
 */
class DoctorPolicy
{
    public function __construct(private CurrentShop $currentShop) {}

    public function viewAny(User $user): bool
    {
        return $this->currentShop->isOwner() || $this->currentShop->role() === ShopRole::Staff;
    }

    /**
     * The owner, or reception with "Doctors and services" switched on.
     */
    private function changesDoctors(): bool
    {
        return $this->currentShop->isOwner()
            || ($this->currentShop->role() === ShopRole::Staff && $this->currentShop->allows(StaffPermission::ManageDoctors));
    }

    public function create(User $user): bool
    {
        return $this->currentShop->isOwner();
    }

    public function update(User $user, Doctor $doctor): bool
    {
        return $this->changesDoctors() && $doctor->shop_id === $this->currentShop->id();
    }

    /**
     * Who may give a doctor a login (or take it away): the owner.
     */
    public function manageLogin(User $user, Doctor $doctor): bool
    {
        return $this->currentShop->isOwner() && $doctor->shop_id === $this->currentShop->id();
    }

    /**
     * The owner for any doctor of the clinic; a doctor (or an owner who treats too) for their own row only.
     */
    public function manageSchedule(User $user, Doctor $doctor): bool
    {
        if ($doctor->shop_id !== $this->currentShop->id()) {
            return false;
        }

        return $this->changesDoctors()
            || ($this->currentShop->role() === ShopRole::Doctor && $doctor->user_id !== null && $doctor->user_id === $user->id);
    }

    /**
     * What patients and the AI assistant are told about a doctor (bio, languages, experience, photo): the owner's for
     * anyone, a doctor's for their own row.
     */
    public function manageProfile(User $user, Doctor $doctor): bool
    {
        return $this->manageSchedule($user, $doctor);
    }

    /**
     * Which of the clinic's services the doctor does, with their own time and note (and price, if the clinic lets them).
     */
    public function manageServices(User $user, Doctor $doctor): bool
    {
        return $this->manageSchedule($user, $doctor);
    }

    /**
     * Anyone in the clinic's team may see a doctor's photo (the owner's and the doctor's own pages show it).
     */
    public function viewPhoto(User $user, Doctor $doctor): bool
    {
        return $doctor->shop_id === $this->currentShop->id() && $this->currentShop->check();
    }

    public function delete(User $user, Doctor $doctor): bool
    {
        return $this->manageLogin($user, $doctor);
    }
}
