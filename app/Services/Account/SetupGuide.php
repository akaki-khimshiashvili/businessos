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
    /** The steps, in the order the guide shows them. "assistant" only on plans where the AI answers buyers. */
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

        $keys = array_values(array_filter(self::STEPS, fn (string $key): bool => $key !== 'assistant' || $shop->aiAnswersInPlan()));

        return array_map(fn (string $key): array => ['key' => $key, 'done' => $done[$key]], $keys);
    }

    /**
     * Whether the guide still has something to show: not hidden by the owner and not every step done.
     */
    public function isOpen(Shop $shop): bool
    {
        // The steps are a shop's (products, delivery, website): a clinic has none.
        if ($shop->isClinic() || $this->isHidden($shop)) {
            return false;
        }

        return collect($this->steps($shop))->contains('done', false);
    }

    /**
     * Where an owner lands after signing in: the first steps while their shop is brand new (no products yet and the
     * guide not hidden), otherwise the orders. Staff always start at the orders. Clinics start at their services.
     */
    public function landingRoute(User $user): string
    {
        $shop = $user->shops()->wherePivot('role', ShopRole::Owner->value)->oldest('shops.id')->first();

        // The shop the app will open (see ResolveCurrentShop): a clinic has no orders or setup steps.
        $opened = $user->memberships()->with('shop')->orderBy('id')->first()?->shop;

        if ($opened?->isClinic() === true) {
            return 'calendar.index';
        }

        if ($shop === null || $shop->isClinic() || $this->isHidden($shop)) {
            return 'orders.index';
        }

        $empty = $this->currentShop->runAs($shop, fn (): bool => ! Product::query()->exists());

        return $empty ? 'start' : 'orders.index';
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
