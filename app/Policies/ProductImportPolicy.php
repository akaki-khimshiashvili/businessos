<?php

namespace App\Policies;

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
        return $this->currentShop->isOwner();
    }

    public function view(User $user, ProductImport $import): bool
    {
        return $this->currentShop->isOwner() && $import->shop_id === $this->currentShop->id();
    }

    public function update(User $user, ProductImport $import): bool
    {
        return $this->view($user, $import);
    }
}
