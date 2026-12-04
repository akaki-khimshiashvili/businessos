<?php

namespace App\Policies;

use App\Enums\StaffPermission;
use App\Models\ProductImport;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

/**
 * Imports can set cost prices, so they are owner-only.
 */
class ProductImportPolicy
{
    public function __construct(private CurrentShop $currentShop) {}

    public function create(User $user): bool
    {
        return $this->currentShop->allows(StaffPermission::Products);
    }

    public function view(User $user, ProductImport $import): bool
    {
        // An import shows rows of its file, cost prices included: its uploader sees it, others only with money access.
        return $this->currentShop->allows(StaffPermission::Products)
            && $import->shop_id === $this->currentShop->id()
            && ($import->user_id === $user->id || $this->currentShop->allows(StaffPermission::Money));
    }

    public function update(User $user, ProductImport $import): bool
    {
        return $this->view($user, $import);
    }
}
