<?php

namespace App\Services\Reports;

use App\Enums\ChatStatus;
use App\Enums\OrderStatus;
use App\Models\ChatConversation;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RecurringExpense;
use App\Models\Shop;
use Carbon\CarbonImmutable;

/**
 * The owner's day at a glance: yesterday's sales, what to confirm and send today, chats waiting for the team, stock
 * running out and payments due. Run with the shop selected.
 */
class MorningSummary
{
    /**
     * What the owner can pick for the summary, with the figures each part is made of.
     *
     * @var array<string, list<string>>
     */
    public const TOPICS = [
        'chats' => ['chatsWaiting'],
        'orders' => ['toConfirm', 'toSend'],
        'courier' => ['withCourier'],
        'stock' => ['soldOut', 'lowStock'],
        'payments' => ['paymentsDue', 'paymentsDueAmount'],
        'yesterday' => ['yesterdayOrders', 'yesterdayRevenue'],
    ];

    /**
     * @return array{yesterdayOrders: int, yesterdayRevenue: int, toConfirm: int, toSend: int, withCourier: int, chatsWaiting: int, lowStock: int, soldOut: int, paymentsDue: int, paymentsDueAmount: int}
     */
    public function for(Shop $shop): array
    {
        $today = CarbonImmutable::today();
        $yesterday = Order::query()
            ->whereBetween('created_at', [$today->subDay(), $today])
            ->whereNotIn('status', [OrderStatus::Cancelled]);

        $byStatus = Order::query()
            ->whereIn('status', [OrderStatus::New, OrderStatus::Confirmed, OrderStatus::Packed, OrderStatus::Sent])
            ->toBase()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $activeVariants = ProductVariant::query()->whereIn('product_id', Product::query()->where('is_active', true)->select('id'));
        $threshold = (int) config('businessos.stock.low_threshold');
        $due = RecurringExpense::query()
            ->where('is_active', true)
            ->whereDate('next_due_on', '<=', $today)
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhereColumn('next_due_on', '<=', 'ends_on'));

        return [
            'yesterdayOrders' => (clone $yesterday)->count(),
            'yesterdayRevenue' => (int) (clone $yesterday)->sum('total'),
            'toConfirm' => (int) ($byStatus[OrderStatus::New->value] ?? 0),
            'toSend' => (int) ($byStatus[OrderStatus::Confirmed->value] ?? 0) + (int) ($byStatus[OrderStatus::Packed->value] ?? 0),
            'withCourier' => (int) ($byStatus[OrderStatus::Sent->value] ?? 0),
            'chatsWaiting' => $this->chatsWaiting($shop),
            'lowStock' => (clone $activeVariants)->where('stock_qty', '>', 0)->where('stock_qty', '<=', $threshold)->count(),
            'soldOut' => (clone $activeVariants)->where('stock_qty', '<=', 0)->count(),
            'paymentsDue' => (clone $due)->count(),
            'paymentsDueAmount' => (int) (clone $due)->sum('amount'),
        ];
    }

    /**
     * Only the figures of the parts the owner picked.
     *
     * @param  array<string, int>  $summary
     * @param  list<string>  $topics
     * @return array<string, int>
     */
    public static function only(array $summary, array $topics): array
    {
        return array_intersect_key($summary, array_flip(array_merge(...array_values(array_intersect_key(self::TOPICS, array_flip($topics))))));
    }

    /**
     * Whether there is anything to tell: a shop with no orders, chats or stock yet gets no notification.
     *
     * @param  array<string, int>  $summary
     */
    public static function isEmpty(array $summary): bool
    {
        return array_sum($summary) === 0;
    }

    /**
     * Open chats the team has to answer: everything not being answered by the AI assistant (blocked buyers wait for the
     * team whenever it suits them, so they do not count).
     */
    private function chatsWaiting(Shop $shop): int
    {
        $aiEnabled = $shop->aiRepliesEnabled();

        return ChatConversation::query()
            ->where('status', ChatStatus::Open)
            ->whereNull('ai_blocked_at')
            ->when($aiEnabled, fn ($query) => $query->where(fn ($query) => $query
                ->whereNotNull('handoff_reason')
                ->orWhere('handler', ChatConversation::HANDLER_PERSON)
                ->orWhereNull('channel_connection_id')))
            ->count();
    }
}
