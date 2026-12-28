<?php

namespace App\Enums;

/**
 * What a shop sells. It decides what the two options of a product are called (a dress has a size and a color,
 * a cream a volume and a shade, honey a weight and a flavor) and which values the product form offers in one tap.
 * Shops can rename the options themselves; these are the starting points.
 */
enum ShopType: string
{
    case Clothing = 'clothing';
    case Shoes = 'shoes';
    case Cosmetics = 'cosmetics';
    case Jewelry = 'jewelry';
    case Electronics = 'electronics';
    case Food = 'food';
    case Home = 'home';
    case Other = 'other';

    /**
     * English label (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::Clothing => 'Clothing',
            self::Shoes => 'Shoes',
            self::Cosmetics => 'Cosmetics and perfume',
            self::Jewelry => 'Jewelry and accessories',
            self::Electronics => 'Electronics',
            self::Food => 'Food and sweets',
            self::Home => 'Home and decor',
            self::Other => 'Something else',
        };
    }

    /**
     * The names of a product's two options (translation keys), e.g. ['Size', 'Color'].
     *
     * @return array{0: string, 1: string}
     */
    public function optionLabels(): array
    {
        return match ($this) {
            self::Clothing, self::Shoes, self::Home => ['Size', 'Color'],
            self::Cosmetics => ['Volume', 'Shade'],
            self::Jewelry => ['Size', 'Material'],
            self::Electronics => ['Model', 'Color'],
            self::Food => ['Weight', 'Flavor'],
            self::Other => ['Option', 'Color'],
        };
    }

    /**
     * First-option values the product form offers as one-tap buttons.
     *
     * @return list<string>
     */
    public function quickValues(): array
    {
        return match ($this) {
            self::Clothing => ['XS', 'S', 'M', 'L', 'XL', 'XXL'],
            self::Shoes => ['36', '37', '38', '39', '40', '41', '42', '43', '44'],
            self::Cosmetics => ['30 ml', '50 ml', '100 ml'],
            self::Jewelry => ['16', '17', '18', '19'],
            self::Food => ['250 g', '500 g', '1 kg'],
            self::Electronics, self::Home, self::Other => [],
        };
    }

    /**
     * Buyers pick by fit (body measurements help them choose), so size replies ask for them.
     */
    public function sellsByFit(): bool
    {
        return $this === self::Clothing || $this === self::Shoes;
    }

    /**
     * A number from config businessos.leads that depends on what the shop sells: a cake is decided today, a sofa in weeks.
     */
    public function leadSetting(string $name): int
    {
        return (int) config("businessos.leads.{$name}.{$this->value}", config("businessos.leads.{$name}.default"));
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $type): string => $type->value, self::cases());
    }
}
