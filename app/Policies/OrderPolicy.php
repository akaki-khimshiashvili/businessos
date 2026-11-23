<?php

namespace App\Policies;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

/**
 * The whole team takes and moves orders. Only the owner deletes them, and only before anything happened to them
 * (new or cancelled), so stock and money history stay intact. Profit is guarded by ShopPolicy::viewFinancials.
 */
class OrderPolicy
{
    public function __construct(private CurrentShop $currentShop) {}

    public function viewAny(User $user): bool
    {
        return $this->currentShop->membership() !== null;
    }

    public function view(User $user, Order $order): bool
    {
        return $this->viewAny($user) && $order->shop_id === $this->currentShop->id();
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Order $order): bool
    {
        return $this->view($user, $order);
    }

    public function delete(User $user, Order $order): bool
    {
        return $this->currentShop->isOwner()
            && $order->shop_id === $this->currentShop->id()
            && ! $order->status->holdsStock()
            && $order->status !== OrderStatus::Returned;
    }
}
