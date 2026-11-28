<?php

namespace App\Enums;

/**
 * The shop's subscription plan. Every plan has the whole app (orders, products, chats, finances, team) and the AI that
 * sorts chats and drafts sales; they differ in how many chats the AI assistant may answer each month (none on Lite).
 * Prices and chats live in config('businessos.plans').
 */
enum Plan: string
{
    /** The whole app with AI sorting and AI sale drafts, but no AI replies to buyers: the team answers every chat. */
    case Lite = 'lite';

    /** The entry plan with AI replies: a small number of AI chats. */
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

    /**
     * Whether the AI may write to buyers on this plan: answer chats on its own, or suggest replies to the team.
     */
    public function answersChats(): bool
    {
        return $this !== self::Lite;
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
            self::Lite => 'Lite',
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
            self::Lite => 'AI sorts, you answer.',
            self::Basic => 'For a new shop.',
            self::Start => 'A few orders a day.',
            self::Business => 'Sales every day.',
            self::Pro => 'For busy, heavily loaded businesses.',
        };
    }
}
