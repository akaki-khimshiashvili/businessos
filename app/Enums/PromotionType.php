<?php

namespace App\Enums;

/**
 * Kinds of sale a shop can run. Settings per kind (money in tetri):
 *
 * - Percent: {percent} off each item;
 * - AmountOff: {amount} off each item;
 * - FixedPrice: each item costs {price};
 * - BuyGet: buy {buy}, get {get} more at {get_percent}% off (100 = free): 1+1, 2+1, 1+2, "second one half price";
 * - Bundle: {quantity} items for {price} together ("3 for 100 ₾");
 * - OrderDiscount: an order of at least {min_total} gets {percent}% or {amount} off;
 * - FreeDelivery: free courier delivery (from {min_total}, optional);
 * - Gift: {gift_product_id} free with the order (from {min_total}, optional).
 */
enum PromotionType: string
{
    case Percent = 'percent';
    case AmountOff = 'amount_off';
    case FixedPrice = 'fixed_price';
    case BuyGet = 'buy_get';
    case Bundle = 'bundle';
    case OrderDiscount = 'order_discount';
    case FreeDelivery = 'free_delivery';
    case Gift = 'gift';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $case): string => $case->value, self::cases());
    }

    /**
     * Lowers the price of each item on its own (the other kinds work on the order as a whole).
     */
    public function isItemPrice(): bool
    {
        return in_array($this, [self::Percent, self::AmountOff, self::FixedPrice], true);
    }

    /**
     * Needs several items in the order ("1+1", "3 for 100 ₾").
     */
    public function isMultiBuy(): bool
    {
        return in_array($this, [self::BuyGet, self::Bundle], true);
    }

    /**
     * English label (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::Percent => 'Percent off',
            self::AmountOff => 'Amount off',
            self::FixedPrice => 'Special price',
            self::BuyGet => 'Buy X, get Y',
            self::Bundle => 'Bundle price',
            self::OrderDiscount => 'Order discount',
            self::FreeDelivery => 'Free delivery',
            self::Gift => 'Free gift',
        };
    }
}
