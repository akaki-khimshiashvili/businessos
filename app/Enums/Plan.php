<?php

namespace App\Enums;

/**
 * The shop's subscription plan. Every plan has the whole app (orders, products, chats, finances, team); they differ in
 * how many chats the AI assistant may take on each month. Prices and chats live in config('businessos.plans').
 */
enum Plan: string
{
    /** The entry plan: the whole app and a small number of AI chats. */
    case Basic = 'basic';

    case Start = 'start';

    /** Shown as the most popular. */
    case Business = 'business';

    case Pro = 'pro';

    /**
     * Monthly price in tetri.
     */
    public function monthlyPrice(): int
    {
        return (int) config("businessos.plans.{$this->value}.price");
    }

    /**
     * Monthly price without the current sale, in tetri; null when the plan is not on sale.
     */
    public function regularPrice(): ?int
    {
        $regular = config("businessos.plans.{$this->value}.regular");

        return $regular !== null && (int) $regular > $this->monthlyPrice() ? (int) $regular : null;
    }

    /**
     * Price for a year paid at once, in tetri: some months are free.
     */
    public function yearlyPrice(): int
    {
        return $this->monthlyPrice() * (int) config('businessos.billing.yearly_months');
    }

    /**
     * Chats the AI assistant may take on each month.
     */
    public function aiChats(): int
    {
        return (int) config("businessos.plans.{$this->value}.ai_chats");
    }

    public function isPopular(): bool
    {
        return $this === self::Business;
    }

    /**
     * English name (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::Basic => 'Basic',
            self::Start => 'Start',
            self::Business => 'Business',
            self::Pro => 'Pro',
        };
    }

    /**
     * Who it is for, in one line (translation key).
     */
    public function pitch(): string
    {
        return match ($this) {
            self::Basic => 'For a new shop: everything in one place, and AI for your first chats.',
            self::Start => 'For a shop getting a few orders a day.',
            self::Business => 'For a busy shop that sells every day.',
            self::Pro => 'For big shops with many chats a day.',
        };
    }
}
