<?php

namespace App\Services\Account;

use App\Enums\ShopRole;
use App\Models\ChannelConnection;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;

/**
 * The first steps of a new shop, each worked out from what the shop already has: details, products, delivery and
 * payment, connected accounts, the website and answers for buyers. The owner can hide the guide and bring it back
 * from Settings (shop setting "setup_hidden").
 */
class SetupGuide
{
    /** The steps, in the order the guide shows them. */
    public const STEPS = ['shop', 'products', 'delivery', 'channels', 'assistant', 'website', 'answers'];

    public function __construct(private CurrentShop $currentShop) {}

    /**
     * Each step with whether it is done. Read in the shop's own scope.
     *
     * @return list<array{key: string, done: bool}>
     */
    public function steps(Shop $shop): array
    {
        $done = $this->currentShop->runAs($shop, fn (): array => [
            'shop' => filled($shop->phone) && filled($shop->city),
            'products' => Product::query()->exists(),
            'delivery' => array_key_exists('delivery_fee', $shop->settings ?? []) || $shop->deliveryZones() !== [] || $shop->deliverySlots() !== [],
            'channels' => ChannelConnection::query()->where('is_demo', false)->exists(),
            // The assistant starts switched off: without this step new owners connected Instagram and nothing answered.
            // Once turned on it stays done (setting "ai_setup_done"): switching it off later is a choice, not a missing step.
            'assistant' => ($shop->settings['ai_replies'] ?? false) === true || ($shop->settings['ai_setup_done'] ?? false) === true,
            'website' => ShopWebsite::query()->whereNotNull('published_at')->exists(),
            'answers' => $shop->faq() !== null || $shop->returnPolicy() !== null,
        ]);

        return array_map(fn (string $key): array => ['key' => $key, 'done' => $done[$key]], self::STEPS);
    }

    /**
     * Whether the guide still has something to show: not hidden by the owner and not every step done.
     */
    public function isOpen(Shop $shop): bool
    {
        // The steps are a shop's (products, delivery, website): a clinic or responder has none.
        if (! $shop->isShop() || $this->isHidden($shop)) {
            return false;
        }

        return collect($this->steps($shop))->contains('done', false);
    }

    /**
     * How far the setup is, for the card on the Home and orders pages; null when it is done or hidden.
     *
     * @return array{done: int, total: int, next: string|null}|null
     */
    public function progress(Shop $shop): ?array
    {
        if ($this->isHidden($shop)) {
            return null;
        }

        $steps = $this->steps($shop);
        $done = count(array_filter($steps, fn (array $step): bool => $step['done']));

        return $done === count($steps) ? null : [
            'done' => $done,
            'total' => count($steps),
            'next' => collect($steps)->firstWhere('done', false)['key'] ?? null,
        ];
    }

    /**
     * Where someone lands after signing in: an owner on the first steps while their shop is brand new (no products yet
     * and the guide not hidden), otherwise on the Home screen. Staff start at the orders, a clinic at its calendar.
     */
    public function landingRoute(User $user): string
    {
        // The shop the app will open (see ResolveCurrentShop).
        $membership = $user->memberships()->with('shop')->orderBy('id')->first();
        $shop = $membership?->shop;

        if ($shop?->hasBookings() === true) {
            // A doctor starts at their own home screen, the rest of the clinic at the calendar.
            return $membership->role === ShopRole::Doctor ? 'home' : 'calendar.index';
        }

        if ($shop?->isResponder() === true) {
            return 'inbox.index';
        }

        if ($shop === null || $membership->role !== ShopRole::Owner) {
            return 'orders.index';
        }

        if ($this->isHidden($shop)) {
            return 'home';
        }

        $empty = $this->currentShop->runAs($shop, fn (): bool => ! Product::query()->exists());

        return $empty ? 'start' : 'home';
    }

    public function isHidden(Shop $shop): bool
    {
        return ($shop->settings['setup_hidden'] ?? false) === true;
    }

    public function hide(Shop $shop): void
    {
        $shop->update(['settings' => [...($shop->settings ?? []), 'setup_hidden' => true]]);
    }

    public function show(Shop $shop): void
    {
        $shop->update(['settings' => [...($shop->settings ?? []), 'setup_hidden' => false]]);
    }
}
