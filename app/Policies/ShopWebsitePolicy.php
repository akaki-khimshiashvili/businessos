<?php

namespace App\Policies;

use App\Enums\StaffPermission;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

/**
 * The whole team can see the website and copy its links (they share them in chats); only the owner chooses its
 * address, changes how it looks and publishes it.
 */
class ShopWebsitePolicy
{
    public function __construct(private CurrentShop $currentShop) {}

    public function view(User $user): bool
    {
        return $this->currentShop->membership() !== null;
    }

    public function manage(User $user): bool
    {
        return $this->currentShop->allows(StaffPermission::Website);
    }
}
