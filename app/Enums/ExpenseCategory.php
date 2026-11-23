<?php

namespace App\Enums;

/**
 * Spending categories. The spec's ads/packaging/other, plus the fixed costs small shops pay every month.
 */
enum ExpenseCategory: string
{
    case Ads = 'ads';
    case Packaging = 'packaging';
    case Rent = 'rent';
    case Salaries = 'salaries';
    case Delivery = 'delivery';
    case Subscriptions = 'subscriptions';
    case Utilities = 'utilities';
    case Taxes = 'taxes';
    case Other = 'other';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $case): string => $case->value, self::cases());
    }

    /**
     * English label (translation key), same as the app shows ("Ads", "Subscriptions").
     */
    public function label(): string
    {
        return ucfirst($this->value);
    }
}
