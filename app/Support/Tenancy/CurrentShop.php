<?php

namespace App\Support\Tenancy;

use App\Enums\ShopRole;
use App\Enums\StaffPermission;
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
     * A clinic's doctor starts at their own home screen: today's visits, then the calendar.
     */
    public function isClinicDoctor(): bool
    {
        return $this->role() === ShopRole::Doctor && $this->shop?->hasBookings() === true;
    }

    /**
     * Whether the signed-in person may do it in this shop: owners always, staff as the owner set it.
     */
    public function allows(StaffPermission $permission): bool
    {
        return $this->membership?->allows($permission) ?? false;
    }

    /**
     * Where this person starts: a shop's owner on the Home screen; staff on orders, else chats, else products (which
     * every member sees). A clinic starts at its calendar, an AI responder at its chats.
     */
    public function homeRoute(): string
    {
        return match (true) {
            $this->isClinicDoctor() => 'home',
            $this->shop?->hasBookings() === true => 'calendar.index',
            $this->shop?->isResponder() === true => 'inbox.index',
            $this->isOwner() => 'home',
            $this->allows(StaffPermission::Orders) => 'orders.index',
            $this->allows(StaffPermission::Chats) => 'inbox.index',
            default => 'products.index',
        };
    }

    /**
     * The page to send someone already signed in to: the Home screen for a shop's owner, orders for its staff, the
     * calendar for a clinic, chats for an AI responder.
     */
    public function startRoute(): string
    {
        return match (true) {
            $this->isClinicDoctor() => 'home',
            $this->shop?->hasBookings() === true => 'calendar.index',
            $this->shop?->isResponder() === true => 'inbox.index',
            $this->isOwner() => 'home',
            default => 'orders.index',
        };
    }

    /**
     * The first Marketing tab this person may open: posts, else sales (which every member sees).
     */
    public function marketingRoute(): string
    {
        return $this->allows(StaffPermission::Posts) ? 'posts.index' : 'sales.index';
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
