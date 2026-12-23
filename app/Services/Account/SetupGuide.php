<?php

namespace App\Services\Account;

use App\Enums\ShopRole;
use App\Models\ChannelConnection;
use App\Models\Doctor;
use App\Models\KnowledgeEntry;
use App\Models\Product;
use App\Models\Service;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Models\User;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;

/**
 * The first steps of a new business, each worked out from what it already has. Every kind of business has its own: a
 * shop's products and delivery, a clinic's or appointments business's hours, services and specialists, an AI
 * responder's knowledge. The owner can hide the guide and bring it back from More (shop setting "setup_hidden").
 */
class SetupGuide
{
    /** A shop's steps, in the order the guide shows them. */
    public const SHOP_STEPS = ['shop', 'products', 'delivery', 'channels', 'assistant', 'website', 'answers'];

    /** A clinic's or appointments business's steps. */
    public const BOOKING_STEPS = ['shop', 'hours', 'services', 'doctors', 'channels', 'assistant', 'knowledge', 'booking_page'];

    /** An AI responder's steps: the accounts come before the knowledge, which can be filled in from them. */
    public const RESPONDER_STEPS = ['shop', 'channels', 'knowledge', 'assistant'];

    public function __construct(private CurrentShop $currentShop) {}

    /**
     * Each step with whether it is done. Read in the shop's own scope.
     *
     * @return list<array{key: string, done: bool}>
     */
    public function steps(Shop $shop): array
    {
        $keys = match (true) {
            $shop->hasBookings() => self::BOOKING_STEPS,
            $shop->isResponder() => self::RESPONDER_STEPS,
            default => self::SHOP_STEPS,
        };

        return $this->currentShop->runAs($shop, fn (): array => array_map(fn (string $key): array => ['key' => $key, 'done' => $this->isDone($key, $shop)], $keys));
    }

    private function isDone(string $step, Shop $shop): bool
    {
        return match ($step) {
            'shop' => filled($shop->phone) && filled($shop->city),
            'products' => Product::query()->exists(),
            'delivery' => array_key_exists('delivery_fee', $shop->settings ?? []) || $shop->deliveryZones() !== [] || $shop->deliverySlots() !== [],
            'hours' => BookingRules::for($shop)->hasHours(),
            'services' => Service::query()->where('is_active', true)->exists(),
            // Someone to book with, and nobody's service left without a person: such a service has no free times.
            'doctors' => Doctor::query()->where('is_active', true)->whereHas('services')->exists()
                && Service::query()->where('is_active', true)->whereDoesntHave('doctors', fn ($query) => $query->where('is_active', true))->doesntExist(),
            'knowledge' => KnowledgeEntry::query()->where('is_active', true)->exists(),
            'booking_page' => $shop->booking_page_enabled,
            'channels' => ChannelConnection::query()->where('is_demo', false)->exists(),
            // The assistant starts switched off: without this step new owners connected Instagram and nothing answered.
            // Once turned on it stays done (setting "ai_setup_done"): switching it off later is a choice, not a missing step.
            'assistant' => ($shop->settings['ai_replies'] ?? false) === true || ($shop->settings['ai_setup_done'] ?? false) === true,
            'website' => ShopWebsite::query()->whereNotNull('published_at')->exists(),
            'answers' => $shop->faq() !== null || $shop->returnPolicy() !== null,
        };
    }

    /**
     * Whether the guide still has something to show: not hidden by the owner and not every step done.
     */
    public function isOpen(Shop $shop): bool
    {
        return $this->progress($shop) !== null;
    }

    /**
     * How far the setup is, for the card on the page the owner starts at; null when it is done or hidden.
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
     * Where someone lands after signing in: an owner on the first steps while their business is brand new (no products,
     * services or knowledge yet and the guide not hidden), otherwise on their usual first screen: Home, a clinic's
     * calendar, a responder's chats. Staff start at the orders.
     */
    public function landingRoute(User $user): string
    {
        // The shop the app will open (see ResolveCurrentShop).
        $membership = $user->memberships()->with('shop')->orderBy('id')->first();
        $shop = $membership?->shop;

        if ($shop !== null && $membership->role === ShopRole::Owner && ! $this->isHidden($shop) && $this->isEmpty($shop)) {
            return 'start';
        }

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

        return 'home';
    }

    /**
     * Whether the business has nothing yet of what it sells or tells.
     */
    private function isEmpty(Shop $shop): bool
    {
        return $this->currentShop->runAs($shop, fn (): bool => match (true) {
            $shop->hasBookings() => Service::query()->doesntExist(),
            $shop->isResponder() => KnowledgeEntry::query()->doesntExist(),
            default => Product::query()->doesntExist(),
        });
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
