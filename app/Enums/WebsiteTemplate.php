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
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $template): string => $template->value, self::cases());
    }
}
