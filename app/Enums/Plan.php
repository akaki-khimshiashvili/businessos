<?php

namespace App\Enums;

use App\Models\Shop;
use App\Services\Billing\SubscriptionBilling;
use App\Support\Tenancy\CurrentShop;

/**
 * The shop's subscription plan. Every plan has the whole app (orders, products, chats, finances, team, website) and the
 * AI that sorts chats and drafts sales; they differ in how many replies the AI assistant may send each month, how many
 * products may be for sale, how many people may join the team and how much AI ads advice the shop gets. Prices and
 * limits live in config('businessos.plans').
 *
 * Clinics have a family of their own (the Clinic* cases), priced by bookable doctors; AI responders have one too (the Responder* cases). A business only ever sees and buys
 * the plans of its own type: list them with forType(), never cases().
 */
enum Plan: string
{
    /** The entry plan, shown as "Starter". */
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

    /** Appointments: shown as "Solo". */
    case AppointmentsSolo = 'appointments_solo';

    /** Shown as "Team": the most popular appointments plan. */
    case AppointmentsTeam = 'appointments_team';

    /** Shown as "Studio". */
    case AppointmentsStudio = 'appointments_studio';

    /** Shown as "Network". */
    case AppointmentsNetwork = 'appointments_network';

    /** Responder: shown as "Starter". */
    case ResponderStart = 'responder_start';

    /** Shown as "Standard": the most popular responder plan. */
    case ResponderStandard = 'responder_standard';

    /** Shown as "Plus". */
    case ResponderPlus = 'responder_plus';

    public function businessType(): BusinessType
    {
        return match ($this) {
            self::Start, self::Business, self::Pro => BusinessType::Shop,
            self::ClinicSolo, self::ClinicPractice, self::ClinicTeam, self::ClinicCenter => BusinessType::Clinic,
            self::AppointmentsSolo, self::AppointmentsTeam, self::AppointmentsStudio, self::AppointmentsNetwork => BusinessType::Appointments,
            self::ResponderStart, self::ResponderStandard, self::ResponderPlus => BusinessType::Responder,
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
        return self::from((string) config(match ($type) {
            BusinessType::Clinic => 'businessos.billing.clinic_default_plan',
            BusinessType::Appointments => 'businessos.billing.appointments_default_plan',
            BusinessType::Responder => 'businessos.billing.responder_default_plan',
            BusinessType::Shop => 'businessos.billing.default_plan',
        }));
    }

    /**
     * The plan the free trial gives.
     */
    public static function trialFor(BusinessType $type): self
    {
        return self::from((string) config(match ($type) {
            BusinessType::Clinic => 'businessos.billing.trial.clinic_plan',
            BusinessType::Appointments => 'businessos.billing.trial.appointments_plan',
            BusinessType::Responder => 'businessos.billing.trial.responder_plan',
            BusinessType::Shop => 'businessos.billing.trial.plan',
        }));
    }

    /**
     * No listed price: it is agreed with each business, so it cannot be bought or renewed by card.
     */
    public function isByAgreement(): bool
    {
        return config("businessos.plans.{$this->value}.price") === null;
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
     * Replies the AI assistant may send each month.
     */
    public function aiReplies(): int
    {
        return (int) config("businessos.plans.{$this->value}.ai_replies");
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
     * How many products may be for sale at once; null means no limit (clinic plans).
     */
    public function productLimit(): ?int
    {
        $limit = config("businessos.plans.{$this->value}.products");

        return $limit === null ? null : (int) $limit;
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
     * How many text-message segments a booking shop may send a month; 0 for plans without bookings.
     */
    public function smsPerMonth(): int
    {
        return (int) config("businessos.plans.{$this->value}.sms");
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

    public function isPopular(): bool
    {
        return $this === self::Business || $this === self::ClinicPractice || $this === self::AppointmentsTeam || $this === self::ResponderStandard;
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
            self::ClinicSolo => 'Solo',
            self::ClinicPractice => 'Practice',
            self::ClinicTeam => 'Clinic',
            self::ClinicCenter => 'Center',
            self::AppointmentsSolo => 'Solo',
            self::AppointmentsTeam => 'Team',
            self::AppointmentsStudio => 'Studio',
            self::AppointmentsNetwork => 'Network',
            self::ResponderStart => 'Starter',
            self::ResponderStandard => 'Standard',
            self::ResponderPlus => 'Plus',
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
            self::ClinicSolo => 'For a doctor who works alone.',
            self::ClinicPractice => 'For a small practice with a few doctors.',
            self::ClinicTeam => 'For a clinic with several specialists.',
            self::ClinicCenter => 'For a large medical center.',
            self::AppointmentsSolo => 'For one person who works alone.',
            self::AppointmentsTeam => 'For a small business with a few specialists.',
            self::AppointmentsStudio => 'For a business with a bigger team.',
            self::AppointmentsNetwork => 'For a large business with many specialists.',
            self::ResponderStart => 'For a small business with a few questions a day.',
            self::ResponderStandard => 'For a business that answers customers every day.',
            self::ResponderPlus => 'For a busy business with a big team.',
        };
    }
}
