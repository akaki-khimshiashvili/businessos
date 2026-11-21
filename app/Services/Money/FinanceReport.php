<?php

namespace App\Services\Money;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Expense;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RecurringExpense;
use App\Models\Shop;
use App\Support\Dates;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The numbers behind the Money screen. Must run with the shop as the current shop (queries are tenant-scoped).
 *
 * Definitions (all amounts in tetri):
 * - Revenue: items minus discounts of orders delivered in the period (delivery fees pass through to the courier).
 * - Product cost: what the delivered items cost the shop (cost price copied onto each order line).
 * - Returns: delivery fees lost on orders returned in the period — the shop pays the courier, the buyer didn't.
 * - Expenses: money recorded as spent in the period (one-off and paid recurring costs).
 * - Profit: revenue − product cost − returns − expenses.
 * - Turnover: everything buyers paid on delivered orders this calendar year (the 1% small-business tax limit counts this).
 */
class FinanceReport
{
    public const RANGES = ['week', 'month', 'year'];

    public const DEFAULT_TURNOVER_LIMIT = 500_000_00;

    /**
     * @return array<string, mixed>
     */
    public function build(Shop $shop, string $range, int $offset, CarbonImmutable $now): array
    {
        [$from, $to] = $this->bounds($range, $offset, $now);
        [$previousFrom, $previousTo] = $this->bounds($range, $offset + 1, $now);

        $summary = $this->summary($from, $to);
        $previous = $this->summary($previousFrom, $previousTo);

        return [
            'range' => $range,
            'offset' => $offset,
            'label' => $this->label($range, $from, $to),
            'isCurrent' => $offset === 0,
            'summary' => $summary,
            'previous' => ['revenue' => $previous['revenue'], 'profit' => $previous['profit'], 'orders' => $previous['orders']],
            'today' => $this->today($now),
            'series' => $this->series($range, $from, $to, $now),
            'channels' => $this->channels($from, $to),
            'pipeline' => $this->pipeline(),
            'topProducts' => $this->topProducts($from, $to),
            'expensesByCategory' => $this->expensesByCategory($from, $to),
            'cod' => $this->cashOnDelivery($from, $to),
            'turnover' => $this->turnover($shop, $now),
            'fixedCosts' => $this->fixedCosts($now),
        ];
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function bounds(string $range, int $offset, CarbonImmutable $now): array
    {
        return match ($range) {
            'week' => [$now->subWeeks($offset)->startOfWeek(), $now->subWeeks($offset)->endOfWeek()],
            'year' => [$now->subYears($offset)->startOfYear(), $now->subYears($offset)->endOfYear()],
            default => [$now->startOfMonth()->subMonths($offset), $now->startOfMonth()->subMonths($offset)->endOfMonth()],
        };
    }

    /**
     * @return array{revenue: int, productCost: int, returns: int, expenses: int, profit: int, grossProfit: int, orders: int, delivered: int, returned: int, cancelled: int, averageOrder: int, returnRate: float}
     */
    public function summary(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $delivered = $this->deliveredBetween($from, $to)
            ->selectRaw('count(*) as orders, coalesce(sum(subtotal - discount), 0) as revenue')
            ->toBase()
            ->first();

        $productCost = (int) OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', OrderStatus::Delivered)
            ->whereBetween('orders.delivered_at', [$from, $to])
            ->sum(DB::raw('order_items.qty * order_items.unit_cost'));

        $created = Order::query()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');

        $returnedInPeriod = Order::query()
            ->where('status', OrderStatus::Returned)
            ->whereBetween('updated_at', [$from, $to]);

        $returnsLoss = (int) (clone $returnedInPeriod)->sum('delivery_fee');
        $expenses = (int) Expense::query()->whereBetween('date', [$from->toDateString(), $to->toDateString()])->sum('amount');

        $revenue = (int) ($delivered->revenue ?? 0);
        $deliveredCount = (int) ($delivered->orders ?? 0);
        $returnedCount = (int) ($created[OrderStatus::Returned->value] ?? 0);
        $deliveredCreated = (int) ($created[OrderStatus::Delivered->value] ?? 0);
        $cancelled = (int) ($created[OrderStatus::Cancelled->value] ?? 0);

        return [
            'revenue' => $revenue,
            'productCost' => $productCost,
            'returns' => $returnsLoss,
            'expenses' => $expenses,
            'grossProfit' => $revenue - $productCost,
            'profit' => $revenue - $productCost - $returnsLoss - $expenses,
            'orders' => (int) $created->sum() - $cancelled,
            'delivered' => $deliveredCount,
            'returned' => $returnedCount,
            'cancelled' => $cancelled,
            'averageOrder' => $deliveredCount > 0 ? intdiv($revenue, $deliveredCount) : 0,
            'returnRate' => $deliveredCreated + $returnedCount > 0 ? round($returnedCount / ($deliveredCreated + $returnedCount) * 100, 1) : 0.0,
        ];
    }

    /**
     * @return array{revenue: int, profit: int, orders: int}
     */
    private function today(CarbonImmutable $now): array
    {
        $summary = $this->summary($now->startOfDay(), $now->endOfDay());

        return ['revenue' => $summary['revenue'], 'profit' => $summary['grossProfit'], 'orders' => $summary['orders']];
    }

    /**
     * Revenue and gross profit (revenue − product cost) per day, or per month for a year.
     *
     * @return list<array{key: string, label: string, revenue: int, grossProfit: int, isFuture: bool}>
     */
    private function series(string $range, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now): array
    {
        $unit = $range === 'year' ? 'month' : 'day';
        $format = $unit === 'month' ? 'Y-m' : 'Y-m-d';
        $bucket = "to_char(date_trunc('{$unit}', orders.delivered_at), '".($unit === 'month' ? 'YYYY-MM' : 'YYYY-MM-DD')."')";

        $revenue = $this->deliveredBetween($from, $to)
            ->selectRaw("{$bucket} as bucket, sum(subtotal - discount) as revenue")
            ->groupByRaw($bucket)
            ->pluck('revenue', 'bucket');

        $cost = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', OrderStatus::Delivered)
            ->whereBetween('orders.delivered_at', [$from, $to])
            ->selectRaw("{$bucket} as bucket, sum(order_items.qty * order_items.unit_cost) as cost")
            ->groupByRaw($bucket)
            ->pluck('cost', 'bucket');

        $points = [];
        $locale = app()->getLocale();

        for ($date = $from; $date->lte($to); $date = $unit === 'month' ? $date->addMonth() : $date->addDay()) {
            $key = $date->format($format);
            $dayRevenue = (int) ($revenue[$key] ?? 0);

            $points[] = [
                'key' => $key,
                'label' => match ($range) {
                    'year' => $date->locale($locale)->translatedFormat('M'),
                    'week' => $date->locale($locale)->translatedFormat('D j'),
                    default => (string) $date->day,
                },
                'revenue' => $dayRevenue,
                'grossProfit' => $dayRevenue - (int) ($cost[$key] ?? 0),
                'isFuture' => $date->gt($now),
            ];
        }

        return $points;
    }

    /**
     * Orders taken per channel in the period, and the revenue they brought once delivered.
     *
     * @return list<array{channel: string, orders: int, revenue: int}>
     */
    private function channels(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return Order::query()
            ->whereBetween('created_at', [$from, $to])
            ->where('status', '!=', OrderStatus::Cancelled)
            ->selectRaw("channel, count(*) as orders, coalesce(sum(case when status = 'delivered' then subtotal - discount else 0 end), 0) as revenue")
            ->groupBy('channel')
            ->orderByDesc('orders')
            ->toBase()
            ->get()
            ->map(fn (object $row): array => ['channel' => (string) $row->channel, 'orders' => (int) $row->orders, 'revenue' => (int) $row->revenue])
            ->values()
            ->all();
    }

    /**
     * Open orders right now, per status (not tied to the selected period).
     *
     * @return array<string, int>
     */
    private function pipeline(): array
    {
        $counts = Order::query()
            ->whereIn('status', OrderStatus::open())
            ->selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');

        $pipeline = [];

        foreach (OrderStatus::open() as $status) {
            $pipeline[$status->value] = (int) ($counts[$status->value] ?? 0);
        }

        return $pipeline;
    }

    /**
     * @return list<array{name: string, qty: int, revenue: int, profit: int}>
     */
    private function topProducts(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', OrderStatus::Delivered)
            ->whereBetween('orders.delivered_at', [$from, $to])
            ->selectRaw('order_items.product_name as name, sum(order_items.qty) as qty, sum(order_items.qty * order_items.unit_price) as revenue, sum(order_items.qty * (order_items.unit_price - order_items.unit_cost)) as profit')
            ->groupBy('order_items.product_name')
            ->orderByDesc('profit')
            ->limit(5)
            ->toBase()
            ->get()
            ->map(fn (object $row): array => ['name' => (string) $row->name, 'qty' => (int) $row->qty, 'revenue' => (int) $row->revenue, 'profit' => (int) $row->profit])
            ->all();
    }

    /**
     * @return list<array{category: string, amount: int}>
     */
    public function expensesByCategory(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return Expense::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('category, sum(amount) as amount')
            ->groupBy('category')
            ->orderByDesc('amount')
            ->toBase()
            ->get()
            ->map(fn (object $row): array => ['category' => (string) $row->category, 'amount' => (int) $row->amount])
            ->all();
    }

    /**
     * Cash-on-delivery money: still with couriers (a snapshot), received this period, and on its way in parcels.
     *
     * @return array{withCouriers: int, withCouriersOrders: int, receivedInPeriod: int, inTransit: int, inTransitOrders: int}
     */
    private function cashOnDelivery(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $withCouriers = Order::query()
            ->where('payment_type', PaymentType::Cod)
            ->where('payment_status', PaymentStatus::CodCollectedByCourier)
            ->selectRaw('count(*) as orders, coalesce(sum(total), 0) as amount')
            ->toBase()
            ->first();

        $inTransit = Order::query()
            ->where('status', OrderStatus::Sent)
            ->where('payment_type', PaymentType::Cod)
            ->selectRaw('count(*) as orders, coalesce(sum(total), 0) as amount')
            ->toBase()
            ->first();

        return [
            'withCouriers' => (int) ($withCouriers->amount ?? 0),
            'withCouriersOrders' => (int) ($withCouriers->orders ?? 0),
            'receivedInPeriod' => (int) $this->deliveredBetween($from, $to)
                ->where('payment_type', PaymentType::Cod)
                ->where('payment_status', PaymentStatus::CodReceived)
                ->sum('total'),
            'inTransit' => (int) ($inTransit->amount ?? 0),
            'inTransitOrders' => (int) ($inTransit->orders ?? 0),
        ];
    }

    /**
     * @return array{amount: int, limit: int, percent: float, projected: int, year: int}
     */
    private function turnover(Shop $shop, CarbonImmutable $now): array
    {
        $amount = (int) $this->deliveredBetween($now->startOfYear(), $now->endOfDay())->sum('total');
        $limit = (int) ($shop->settings['turnover_limit'] ?? self::DEFAULT_TURNOVER_LIMIT);
        $projected = (int) round($amount / max(1, $now->dayOfYear) * ($now->isLeapYear() ? 366 : 365));

        return [
            'amount' => $amount,
            'limit' => $limit,
            'percent' => $limit > 0 ? round($amount / $limit * 100, 1) : 0.0,
            'projected' => $projected,
            'year' => $now->year,
        ];
    }

    /**
     * @return array{monthly: int, next: array{name: string, amount: int, date: string, daysLeft: int}|null}
     */
    public function fixedCosts(CarbonImmutable $now): array
    {
        $schedules = RecurringExpense::query()->where('is_active', true)->orderBy('next_due_on')->get();
        $next = $schedules->first();

        return [
            'monthly' => (int) $schedules->sum(fn (RecurringExpense $expense): int => $expense->monthlyAmount()),
            'next' => $next === null ? null : [
                'name' => $next->name,
                'amount' => $next->amount,
                'date' => $next->next_due_on->locale(app()->getLocale())->translatedFormat('j F'),
                'daysLeft' => (int) $now->startOfDay()->diffInDays($next->next_due_on, false),
            ],
        ];
    }

    private function label(string $range, CarbonImmutable $from, CarbonImmutable $to): string
    {
        $locale = app()->getLocale();

        return match ($range) {
            'week' => $from->locale($locale)->translatedFormat('j M').' – '.$to->locale($locale)->translatedFormat('j M'),
            'year' => (string) $from->year,
            default => Dates::monthYear($from),
        };
    }

    /**
     * @return Builder<Order>
     */
    private function deliveredBetween(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return Order::query()->where('status', OrderStatus::Delivered)->whereBetween('delivered_at', [$from, $to]);
    }
}
