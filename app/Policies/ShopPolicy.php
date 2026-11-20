<?php

namespace App\Policies;

use App\Models\Shop;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

class ShopPolicy
{
    public function __construct(private CurrentShop $currentShop) {}

    /**
     * Shop settings are owner-only.
     */
    public function update(User $user, Shop $shop): bool
    {
        return $this->currentShop->isOwner() && $shop->id === $this->currentShop->id();
    }

    /**
     * Cost prices, profit and the money screen. Staff never see these.
     */
    public function viewFinancials(User $user, Shop $shop): bool
    {
        return $this->update($user, $shop);
    }

    public function manageTeam(User $user, Shop $shop): bool
    {
        return $this->update($user, $shop);
    }
}
