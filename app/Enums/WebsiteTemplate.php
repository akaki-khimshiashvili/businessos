<?php

namespace App\Enums;

/**
 * How a shop's website looks. Each kind of shop has one made for it (a boutique gets an editorial fashion look, a
 * bakery a warm one); the owner can pick any of them. The look itself lives in resources/js/storefront/themes.ts.
 */
enum WebsiteTemplate: string
{
    case Atelier = 'atelier';
    case Stride = 'stride';
    case Glow = 'glow';
    case Lustre = 'lustre';
    case Circuit = 'circuit';
    case Pantry = 'pantry';
    case Nest = 'nest';
    case Market = 'market';

    /** A clinic's site (a static page of services and doctors) comes in eight designs; none is a choice a shop has. */
    case Clinic = 'clinic';
    case ClinicEditorial = 'clinic-editorial';
    case ClinicSoft = 'clinic-soft';
    case ClinicBold = 'clinic-bold';
    case ClinicNoir = 'clinic-noir';
    case ClinicBotanical = 'clinic-botanical';
    case ClinicBlush = 'clinic-blush';
    case ClinicMotor = 'clinic-motor';

    public static function forShopType(ShopType $type): self
    {
        return match ($type) {
            ShopType::Clothing => self::Atelier,
            ShopType::Shoes => self::Stride,
            ShopType::Cosmetics => self::Glow,
            ShopType::Jewelry => self::Lustre,
            ShopType::Electronics => self::Circuit,
            ShopType::Food => self::Pantry,
            ShopType::Home => self::Nest,
            ShopType::Other => self::Market,
        };
    }

    /**
     * The templates an online shop can choose from (a clinic's is not one of them).
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_values(array_map(
            fn (self $template): string => $template->value,
            array_filter(self::cases(), fn (self $template): bool => ! $template->isClinic()),
        ));
    }

    /**
     * Whether this is one of a clinic's designs.
     */
    public function isClinic(): bool
    {
        return in_array($this, self::clinicOptions(), true);
    }

    /**
     * The designs a clinic's owner picks from, in the order shown.
     *
     * @return list<self>
     */
    public static function clinicOptions(): array
    {
        return [
            self::Clinic, self::ClinicEditorial, self::ClinicSoft, self::ClinicBold,
            self::ClinicNoir, self::ClinicBotanical, self::ClinicBlush, self::ClinicMotor,
        ];
    }

    /**
     * The design's name in English (translate with __() where it is shown).
     */
    public function label(): string
    {
        return match ($this) {
            self::Clinic => 'Calm',
            self::ClinicEditorial => 'Editorial',
            self::ClinicSoft => 'Soft',
            self::ClinicBold => 'Bold',
            self::ClinicNoir => 'Noir',
            self::ClinicBotanical => 'Botanical',
            self::ClinicBlush => 'Blush',
            self::ClinicMotor => 'Motor',
            default => ucfirst($this->value),
        };
    }

    /**
     * One line about a clinic design's look (English; translate with __() where it is shown).
     */
    public function description(): string
    {
        return match ($this) {
            self::Clinic => 'Soft teal, rounded and friendly.',
            self::ClinicEditorial => 'Warm paper, serif headlines, a numbered price list.',
            self::ClinicSoft => 'Pastel colors and very rounded cards.',
            self::ClinicBold => 'High contrast, huge type, a strong grid.',
            self::ClinicNoir => 'Black and brass, a price board with serif titles.',
            self::ClinicBotanical => 'Sage and cream, arched shapes, a calm single column.',
            self::ClinicBlush => 'Rose tones, services as a grid of cards.',
            self::ClinicMotor => 'Graphite and orange, numbered tiles with big prices.',
            default => '',
        };
    }
}
