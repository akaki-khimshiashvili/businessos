<?php

namespace App\Services\Leads;

use App\Enums\OrderStatus;
use App\Models\Order;
use Carbon\CarbonInterval;
use Illuminate\Database\Eloquent\Builder;

/**
 * How often a buyer orders, from their own orders that were not cancelled or returned: someone who ordered at least
 * twice has a usual gap, and is due when about that much time has passed since the last order.
 */
class OrderRhythm
{
    /** Orders closer together than this are one purchase in parts, not a habit. */
    private const MIN_DAYS = 3;

    /** Due from a little before the usual gap until twice the gap: after that the habit is broken. */
    private const FROM = 0.9;

    private const UNTIL = 2;

    /** Seconds between orders on average. */
    private const GAP_SQL = 'extract(epoch from (max(orders.created_at) - min(orders.created_at))) / (count(*) - 1)';

    /**
     * Customers due to order again, as customer_id and gap (seconds).
     *
     * @return Builder<Order>
     */
    public function due(): Builder
    {
        $silence = 'extract(epoch from (cast(? as timestamp) - max(orders.created_at)))';
        $now = now()->toDateTimeString();

        return Order::query()
            ->whereNotNull('customer_id')
            ->whereNotIn('status', OrderStatus::notSold())
            ->select('customer_id')
            ->selectRaw(self::GAP_SQL.' as gap')
            ->groupBy('customer_id')
            ->havingRaw('count(*) >= 2')
            ->havingRaw(self::GAP_SQL.' >= ?', [self::MIN_DAYS * 86400])
            ->havingRaw($silence.' between '.self::GAP_SQL.' * '.self::FROM.' and '.self::GAP_SQL.' * '.self::UNTIL, [$now]);
    }

    public function isDue(int $customerId): bool
    {
        return $this->due()->where('customer_id', $customerId)->exists();
    }

    /**
     * "Usually orders every 5 weeks", in the reader's language.
     */
    public function describe(float $gapSeconds): string
    {
        $days = (int) round($gapSeconds / 86400);
        $length = match (true) {
            $days < 14 => CarbonInterval::days($days),
            $days < 60 => CarbonInterval::weeks((int) round($days / 7)),
            default => CarbonInterval::months((int) round($days / 30)),
        };

        return __('Usually orders every :time', ['time' => $length->locale(app()->getLocale())->forHumans()]);
    }
}
