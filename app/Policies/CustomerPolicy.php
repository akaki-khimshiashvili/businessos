<?php

namespace App\Policies;

use App\Models\Customer;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

/**
 * The whole team works with customers; only the owner deletes them.
 */
class CustomerPolicy
{
    public function __construct(private CurrentShop $currentShop) {}

    public function viewAny(User $user): bool
    {
        return $this->currentShop->membership() !== null;
    }

    public function view(User $user, Customer $customer): bool
    {
        return $this->viewAny($user) && $customer->shop_id === $this->currentShop->id();
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Customer $customer): bool
    {
        return $this->view($user, $customer);
    }

    public function delete(User $user, Customer $customer): bool
    {
        return $this->currentShop->isOwner() && $customer->shop_id === $this->currentShop->id();
    }
}
