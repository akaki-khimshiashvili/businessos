<?php

namespace App\Enums;

/**
 * The shop's subscription plan. Every plan has the whole app (orders, products, chats, finances, team, website) and the
 * AI that sorts chats and drafts sales; they differ in how many chats the AI assistant may answer each month, how many
 * people may join the team and how much AI ads advice the shop gets. Prices and limits live in config('businessos.plans').
 */
enum Plan: string
{
    /** The entry plan, shown as "Starter". */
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
     * How many people besides the owner may be on the team (members plus open invites); null means no limit.
     */
    public function teamSeats(): ?int
    {
        $seats = config("businessos.plans.{$this->value}.team");

        return $seats === null ? null : (int) $seats;
    }

    /**
     * How many times a month the AI may write the shop's ads advice.
     */
    public function aiAdvicePerMonth(): int
    {
        return (int) config("businessos.plans.{$this->value}.ai_advice");
    }

    /**
     * The next plan up, the one to suggest when this one runs out; null for the biggest.
     */
    public function next(): ?self
    {
        $cases = self::cases();
        $index = array_search($this, $cases, true);

        return $cases[$index + 1] ?? null;
    }

    /**
     * Whether the AI may write to buyers on this plan: answer chats on its own, or suggest replies to the team. Every
     * plan does today; a plan without AI replies would return false here.
     */
    public function answersChats(): bool
    {
        return true;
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
            self::Start => 'Starter',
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
            self::Start => 'For a shop that is just starting.',
            self::Business => 'For a shop that sells every day.',
            self::Pro => 'For busy shops with a big team.',
        };
    }
}
