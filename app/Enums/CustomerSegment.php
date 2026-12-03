<?php

namespace App\Enums;

/**
 * Where a buyer stands, from their orders (cancelled and returned ones don't count). Windows and the loyal threshold
 * live in config businessos.insights.
 */
enum CustomerSegment: string
{
    /** One order, recently. */
    case New = 'new';

    /** Came back for a second order, recently. */
    case Returning = 'returning';

    /** Orders again and again, recently. */
    case Loyal = 'loyal';

    /** Used to buy, but quiet for a while: the time to remind them. */
    case Slipping = 'slipping';

    /** No order for a long time. */
    case Lost = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::New => __('New'),
            self::Returning => __('Returning'),
            self::Loyal => __('Loyal'),
            self::Slipping => __('Slipping away'),
            self::Lost => __('Lost'),
        };
    }

    /**
     * The segment of a buyer with this many orders, the last one this many days ago; null without orders.
     */
    public static function of(int $orders, ?int $daysSinceLast): ?self
    {
        if ($orders === 0 || $daysSinceLast === null) {
            return null;
        }

        if ($daysSinceLast > self::lostAfterDays()) {
            return self::Lost;
        }

        if ($daysSinceLast > self::activeDays()) {
            return self::Slipping;
        }

        return match (true) {
            $orders >= self::loyalOrders() => self::Loyal,
            $orders >= 2 => self::Returning,
            default => self::New,
        };
    }

    public static function activeDays(): int
    {
        return (int) config('businessos.insights.active_days');
    }

    public static function lostAfterDays(): int
    {
        return (int) config('businessos.insights.lost_after_days');
    }

    public static function loyalOrders(): int
    {
        return (int) config('businessos.insights.loyal_orders');
    }
}
