<?php

namespace App\Policies;

use App\Enums\StaffPermission;
use App\Models\Product;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

/**
 * The whole team keeps the catalog up to date; only the owner deletes products.
 * Cost prices are guarded separately by ShopPolicy::viewFinancials.
 */
class ProductPolicy
{
    public function __construct(private CurrentShop $currentShop) {}

    public function viewAny(User $user): bool
    {
        return $this->currentShop->membership() !== null;
    }

    public function view(User $user, Product $product): bool
    {
        return $this->viewAny($user) && $product->shop_id === $this->currentShop->id();
    }

    /**
     * Every member sees the products (orders need them); changing them is a switch.
     */
    public function create(User $user): bool
    {
        return $this->currentShop->allows(StaffPermission::Products);
    }

    public function update(User $user, Product $product): bool
    {
        return $this->create($user) && $this->view($user, $product);
    }

    public function delete(User $user, Product $product): bool
    {
        return $this->currentShop->allows(StaffPermission::Products) && $this->currentShop->allows(StaffPermission::Delete) && $product->shop_id === $this->currentShop->id();
    }
}
