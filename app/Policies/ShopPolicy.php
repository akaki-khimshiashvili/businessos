<?php

namespace App\Policies;

use App\Enums\StaffPermission;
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
     * Cost prices, profit and the money screen: the owner, and staff the owner allowed.
     */
    public function viewFinancials(User $user, Shop $shop): bool
    {
        return $this->currentShop->allows(StaffPermission::Money) && $shop->id === $this->currentShop->id();
    }

    /**
     * Ad accounts, ad results and spend, and the AI ads advice: the owner, and staff the owner allowed.
     */
    public function manageAds(User $user, Shop $shop): bool
    {
        return $this->currentShop->allows(StaffPermission::Ads) && $shop->id === $this->currentShop->id();
    }

    public function manageTeam(User $user, Shop $shop): bool
    {
        return $this->update($user, $shop);
    }
}
