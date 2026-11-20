<?php

namespace App\Support\Tenancy;

use App\Enums\ShopRole;
use App\Models\Shop;
use App\Models\ShopMember;

/**
 * Holds the shop the current request (or job) acts on.
 *
 * Bound as a scoped singleton: one instance per request / queued job.
 * Shop-owned models refuse to query without it (see BelongsToShop).
 */
class CurrentShop
{
    private ?Shop $shop = null;

    private ?ShopMember $membership = null;

    public function set(Shop $shop, ?ShopMember $membership = null): void
    {
        $this->shop = $shop;
        $this->membership = $membership;
    }

    public function clear(): void
    {
        $this->shop = null;
        $this->membership = null;
    }

    public function check(): bool
    {
        return $this->shop !== null;
    }

    public function get(): ?Shop
    {
        return $this->shop;
    }

    public function id(): ?int
    {
        return $this->shop?->id;
    }

    public function membership(): ?ShopMember
    {
        return $this->membership;
    }

    public function role(): ?ShopRole
    {
        return $this->membership?->role;
    }

    public function isOwner(): bool
    {
        return $this->role() === ShopRole::Owner;
    }

    /**
     * Run a callback with a different shop as the current one (jobs, seeders, console).
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function runAs(Shop $shop, callable $callback): mixed
    {
        [$previousShop, $previousMembership] = [$this->shop, $this->membership];
        $this->set($shop);

        try {
            return $callback();
        } finally {
            $this->shop = $previousShop;
            $this->membership = $previousMembership;
        }
    }
}
