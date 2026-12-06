<?php

namespace App\Enums;

/**
 * What the owner wants most from marketing right now. The advisor plans its advice around it.
 */
enum MarketingGoal: string
{
    case MoreSales = 'more_sales';
    case NewBuyers = 'new_buyers';
    case RepeatBuyers = 'repeat_buyers';
    case MoveSlowSellers = 'move_slow_sellers';
    case Launch = 'launch';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $goal): string => $goal->value, self::cases());
    }
}
