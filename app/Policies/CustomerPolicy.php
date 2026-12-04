<?php

namespace App\Policies;

use App\Enums\StaffPermission;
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
        return $this->currentShop->allows(StaffPermission::Customers);
    }

    public function view(User $user, Customer $customer): bool
    {
        return $this->viewAny($user) && $customer->shop_id === $this->currentShop->id();
    }

    /**
     * Customers are also added while taking an order or answering a chat: that buyer, nobody else.
     */
    public function create(User $user): bool
    {
        return $this->viewAny($user)
            || $this->currentShop->allows(StaffPermission::Orders)
            || $this->currentShop->allows(StaffPermission::Chats);
    }

    /**
     * Finding a buyer by phone while taking an order or answering a chat.
     */
    public function lookup(User $user): bool
    {
        return $this->create($user);
    }

    public function update(User $user, Customer $customer): bool
    {
        return $this->view($user, $customer);
    }

    public function delete(User $user, Customer $customer): bool
    {
        return $this->currentShop->allows(StaffPermission::Customers) && $this->currentShop->allows(StaffPermission::Delete) && $customer->shop_id === $this->currentShop->id();
    }
}
