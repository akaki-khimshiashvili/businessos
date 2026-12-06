<?php

namespace App\Enums;

/**
 * The currencies a shop can sell in and pay for its plan in. Amounts are always stored as integer minor units
 * (tetri / cents): 1 GEL = 100 tetri, 1 USD = 100 cents, 1 EUR = 100 cents.
 */
enum Currency: string
{
    case Gel = 'GEL';
    case Usd = 'USD';
    case Eur = 'EUR';

    public function symbol(): string
    {
        return match ($this) {
            self::Gel => '₾',
            self::Usd => '$',
            self::Eur => '€',
        };
    }

    /**
     * English label (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::Gel => 'Georgian lari',
            self::Usd => 'US dollar',
            self::Eur => 'Euro',
        };
    }

    /**
     * Whether the symbol goes before the number: "$25", "€25", but "25 ₾".
     */
    public function symbolFirst(): bool
    {
        return $this !== self::Gel;
    }

    /**
     * The currencies a shop in this country may choose: lari (or dollars/euros) in Georgia, dollars or euros elsewhere.
     *
     * @return list<self>
     */
    public static function forCountry(string $country): array
    {
        return strtoupper($country) === 'GE' ? [self::Gel, self::Usd, self::Eur] : [self::Usd, self::Eur];
    }
}
