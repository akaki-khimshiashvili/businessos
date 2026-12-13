<?php

namespace App\Enums;

use App\Models\Shop;
use App\Services\Billing\SubscriptionBilling;
use App\Support\Tenancy\CurrentShop;

/**
 * The shop's subscription plan. Every plan has the whole app (orders, products, chats, finances, team, website) and the
 * AI that sorts chats and drafts sales; they differ in how many chats the AI assistant may answer each month (none on
 * Lite), how many people may join the team and how much AI ads advice the shop gets. Prices and limits live in config('businessos.plans').
 *
 * Clinics have a family of their own (the Clinic* cases), priced by bookable doctors. A business only ever sees and buys
 * the plans of its own type: list them with forType(), never cases().
 */
enum Plan: string
{
    /** Everything Starter has except AI replies to buyers: the AI sorts the chats, the team answers them. */
    case Lite = 'lite';

    /** The entry plan with AI replies, shown as "Starter". */
    case Start = 'start';

    /** Shown as the most popular. */
    case Business = 'business';

    case Pro = 'pro';

    /** Shown as "Solo". */
    case ClinicSolo = 'clinic_solo';

    /** Shown as "Practice": the most popular clinic plan. */
    case ClinicPractice = 'clinic_practice';

    /** Shown as "Clinic". */
    case ClinicTeam = 'clinic_team';

    /** Shown as "Center". */
    case ClinicCenter = 'clinic_center';

    public function businessType(): BusinessType
    {
        return match ($this) {
            self::Lite, self::Start, self::Business, self::Pro => BusinessType::Shop,
            self::ClinicSolo, self::ClinicPractice, self::ClinicTeam, self::ClinicCenter => BusinessType::Clinic,
        };
    }

    /**
     * The plans one type of business can have, smallest first.
     *
     * @return list<self>
     */
    public static function forType(BusinessType $type): array
    {
        return array_values(array_filter(self::cases(), fn (self $plan): bool => $plan->businessType() === $type));
    }

    /**
     * The plan a business has until the owner picks one.
     */
    public static function defaultFor(BusinessType $type): self
    {
        return self::from((string) config($type === BusinessType::Clinic ? 'businessos.billing.clinic_default_plan' : 'businessos.billing.default_plan'));
    }

    /**
     * The plan the free trial gives.
     */
    public static function trialFor(BusinessType $type): self
    {
        return self::from((string) config($type === BusinessType::Clinic ? 'businessos.billing.trial.clinic_plan' : 'businessos.billing.trial.plan'));
    }

    /**
     * Monthly price in minor units (tetri / cents) in the given currency; null means the billing currency of the
     * current shop, else lari. A legacy plain number in the config counts as lari.
     */
    public function monthlyPrice(?Currency $currency = null): int
    {
        return self::amountIn(config("businessos.plans.{$this->value}.price"), $currency ?? self::billingCurrency()) ?? 0;
    }

    /**
     * Monthly price without the current sale, in minor units; null when the plan is not on sale in that currency.
     */
    public function regularPrice(?Currency $currency = null): ?int
    {
        $currency ??= self::billingCurrency();
        $regular = self::amountIn(config("businessos.plans.{$this->value}.regular"), $currency);

        return $regular !== null && $regular > $this->monthlyPrice($currency) ? $regular : null;
    }

    /**
     * Price for a year paid at once, in minor units: some months are free.
     */
    public function yearlyPrice(?Currency $currency = null): int
    {
        return $this->monthlyPrice($currency) * (int) config('businessos.billing.yearly_months');
    }

    /**
     * An amount from the config in one currency: the per-currency list, or a plain number for lari only.
     *
     * @param  array<string, int|null>|int|null  $value
     */
    public static function amountIn(mixed $value, Currency $currency): ?int
    {
        if (is_array($value)) {
            $amount = $value[$currency->value] ?? null;

            return $amount === null ? null : (int) $amount;
        }

        return $value !== null && $currency === Currency::Gel ? (int) $value : null;
    }

    /**
     * The billing currency of the current shop, else lari.
     */
    public static function billingCurrency(): Currency
    {
        $shop = app(CurrentShop::class)->get();

        return $shop instanceof Shop ? SubscriptionBilling::currencyFor($shop) : Currency::Gel;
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
     * How many bookable (active) doctors the plan allows; null for shop plans, which have no doctors.
     */
    public function doctorSeats(): ?int
    {
        $seats = config("businessos.plans.{$this->value}.doctors");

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
     * The next plan up in the same family, the one to suggest when this one runs out; null for the biggest.
     */
    public function next(): ?self
    {
        $cases = self::forType($this->businessType());
        $index = array_search($this, $cases, true);

        return $cases[$index + 1] ?? null;
    }

    /**
     * Whether the AI may write to buyers on this plan: answer chats on its own, or suggest replies to the team.
     * Sorting chats, drafting sales and the ads advice work on every plan.
     */
    public function answersChats(): bool
    {
        return $this !== self::Lite;
    }

    public function isPopular(): bool
    {
        return $this === self::Business || $this === self::ClinicPractice;
    }

    /**
     * English name (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::Lite => 'Lite',
            self::Start => 'Starter',
            self::Business => 'Business',
            self::Pro => 'Pro',
            self::ClinicSolo => 'Solo',
            self::ClinicPractice => 'Practice',
            self::ClinicTeam => 'Clinic',
            self::ClinicCenter => 'Center',
        };
    }

    /**
     * Who it is for, in one line (translation key).
     */
    public function pitch(): string
    {
        return match ($this) {
            self::Lite => 'For a shop that answers its own chats.',
            self::Start => 'For a shop that is just starting.',
            self::Business => 'For a shop that sells every day.',
            self::Pro => 'For busy shops with a big team.',
            self::ClinicSolo => 'For a doctor who works alone.',
            self::ClinicPractice => 'For a small practice with a few doctors.',
            self::ClinicTeam => 'For a clinic with several specialists.',
            self::ClinicCenter => 'For a large medical center.',
        };
    }
}
