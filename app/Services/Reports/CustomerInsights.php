<?php

namespace App\Services\Reports;

use App\Enums\CustomerSegment;
use App\Enums\CustomerStage;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use stdClass;

/**
 * Who buys, who comes back, who is drifting away, and each buyer's own history. Run with the shop selected.
 *
 * A purchase is an order that was not cancelled or returned (open orders count). Money values are left out (null)
 * for people who may not see the shop's finances.
 */
class CustomerInsights
{
    /** How many months the "new and returning buyers" chart shows. */
    private const MONTHS = 6;

    /**
     * @return array<string, mixed>
     */
    public function overview(int $days, bool $withMoney, CarbonImmutable $now): array
    {
        $from = $now->subDays($days - 1)->startOfDay();
        $stats = $this->buyerStats();

        $buyersInPeriod = Order::query()
            ->whereNotNull('customer_id')
            ->whereNotIn('status', OrderStatus::notSold())
            ->whereBetween('created_at', [$from, $now])
            ->selectRaw('customer_id, count(*) as orders, sum(subtotal - discount) as spent')
            ->groupBy('customer_id')
            ->toBase()
            ->get()
            ->keyBy('customer_id');

        $newInPeriod = $stats->filter(fn (array $buyer): bool => $buyer['first']->gte($from))->count();
        // Bought before this period too (the rest of the period's buyers are new).
        $returningInPeriod = $buyersInPeriod->keys()->filter(fn (mixed $id): bool => isset($stats[(int) $id]) && $stats[(int) $id]['first']->lt($from))->count();
        $repeatBuyers = $stats->filter(fn (array $buyer): bool => $buyer['orders'] >= 2)->count();
        $spentInPeriod = (int) $buyersInPeriod->sum('spent');

        return [
            'days' => $days,
            'summary' => [
                'buyers' => $buyersInPeriod->count(),
                'newBuyers' => $newInPeriod,
                'returningBuyers' => $returningInPeriod,
                'repeatRate' => $stats->isNotEmpty() ? round($repeatBuyers / $stats->count() * 100, 1) : 0.0,
                'spentPerBuyer' => $withMoney && $buyersInPeriod->isNotEmpty() ? intdiv($spentInPeriod, $buyersInPeriod->count()) : null,
                'potential' => Customer::query()->where('stage', CustomerStage::Lead)->count(),
            ],
            'segments' => $this->segments($stats, $now),
            'topBuyers' => $this->topBuyers($buyersInPeriod, $withMoney),
            'months' => $this->months($now),
            'cities' => $this->cities($from, $now),
            'rules' => [
                'activeDays' => CustomerSegment::activeDays(),
                'lostAfterDays' => CustomerSegment::lostAfterDays(),
                'loyalOrders' => CustomerSegment::loyalOrders(),
            ],
        ];
    }

    /**
     * One buyer: their numbers, where they stand, what they like, and every item they bought.
     *
     * @return array<string, mixed>
     */
    public function profile(Customer $customer, bool $withMoney, CarbonImmutable $now): array
    {
        $orders = $customer->orders()
            ->whereNotIn('status', OrderStatus::notSold())
            ->orderBy('created_at')
            ->get(['id', 'created_at', 'subtotal', 'discount']);

        $first = $orders->first()?->created_at;
        $last = $orders->last()?->created_at;
        $daysSinceLast = $last !== null ? (int) CarbonImmutable::instance($last)->startOfDay()->diffInDays($now->startOfDay()) : null;
        $spent = (int) $orders->sum(fn (Order $order): int => $order->subtotal - $order->discount);
        $gaps = $orders->count() > 1
            ? (int) round(CarbonImmutable::instance($first)->diffInDays(CarbonImmutable::instance($last)) / ($orders->count() - 1))
            : null;

        $items = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'order_items.variant_id')
            ->leftJoin('products', 'products.id', '=', 'product_variants.product_id')
            ->where('orders.customer_id', $customer->id)
            ->orderByDesc('orders.created_at')
            ->orderBy('order_items.id')
            ->get([
                'order_items.product_name', 'order_items.variant_label', 'order_items.qty', 'order_items.unit_price',
                'orders.id as order_id', 'orders.number', 'orders.status', 'orders.created_at as ordered_at',
                'product_variants.product_id', 'product_variants.size', 'products.category',
            ]);

        $bought = $items->reject(fn (OrderItem $item): bool => in_array($item->getAttribute('status'), array_map(fn (OrderStatus $status): string => $status->value, OrderStatus::notSold()), true));

        return [
            'segment' => CustomerSegment::of($orders->count(), $daysSinceLast)?->value,
            'orders' => $orders->count(),
            'spent' => $withMoney ? $spent : null,
            'averageOrder' => $withMoney && $orders->isNotEmpty() ? intdiv($spent, $orders->count()) : null,
            'firstOrder' => $first?->locale(app()->getLocale())->translatedFormat('j M Y'),
            'lastOrder' => $last?->locale(app()->getLocale())->translatedFormat('j M Y'),
            'daysSinceLast' => $daysSinceLast,
            'averageGapDays' => $gaps,
            'units' => (int) $bought->sum('qty'),
            'returnedOrders' => $customer->orders()->where('status', OrderStatus::Returned)->count(),
            'favouriteCategory' => $this->mostCommon($bought->pluck('category')),
            'usualSize' => $this->mostCommon($bought->pluck('size')),
            'items' => $items->take(60)->map(fn (OrderItem $item): array => [
                'name' => $item->product_name,
                'variant' => $item->variant_label,
                'qty' => $item->qty,
                'price' => $item->unit_price,
                'productId' => $item->getAttribute('product_id') !== null ? (int) $item->getAttribute('product_id') : null,
                'orderId' => (int) $item->getAttribute('order_id'),
                'orderNumber' => (int) $item->getAttribute('number'),
                'status' => (string) $item->getAttribute('status'),
                'date' => CarbonImmutable::parse((string) $item->getAttribute('ordered_at'))->locale(app()->getLocale())->translatedFormat('j M Y'),
            ])->values()->all(),
        ];
    }

    /**
     * Every buyer with at least one purchase: order count, first and last order.
     *
     * @return Collection<int, array{orders: int, first: CarbonImmutable, last: CarbonImmutable}>
     */
    private function buyerStats(): Collection
    {
        return Order::query()
            ->whereNotNull('customer_id')
            ->whereNotIn('status', OrderStatus::notSold())
            ->selectRaw('customer_id, count(*) as orders, min(created_at) as first_order, max(created_at) as last_order')
            ->groupBy('customer_id')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->customer_id => [
                'orders' => (int) $row->orders,
                'first' => CarbonImmutable::parse((string) $row->first_order),
                'last' => CarbonImmutable::parse((string) $row->last_order),
            ]]);
    }

    /**
     * @param  Collection<int, array{orders: int, first: CarbonImmutable, last: CarbonImmutable}>  $stats
     * @return list<array{segment: string, count: int}>
     */
    private function segments(Collection $stats, CarbonImmutable $now): array
    {
        $counts = $stats
            ->map(fn (array $buyer): ?CustomerSegment => CustomerSegment::of($buyer['orders'], (int) $buyer['last']->startOfDay()->diffInDays($now->startOfDay())))
            ->filter()
            ->countBy(fn (CustomerSegment $segment): string => $segment->value);

        return array_map(fn (CustomerSegment $segment): array => [
            'segment' => $segment->value,
            'count' => (int) ($counts[$segment->value] ?? 0),
        ], CustomerSegment::cases());
    }

    /**
     * @param  Collection<int|string, stdClass>  $buyersInPeriod
     * @return list<array{id: int, name: string, city: string|null, orders: int, spent: int|null}>
     */
    private function topBuyers(Collection $buyersInPeriod, bool $withMoney): array
    {
        $top = $buyersInPeriod
            ->sortBy([fn (object $a, object $b): int => $withMoney ? (int) $b->spent <=> (int) $a->spent : (int) $b->orders <=> (int) $a->orders])
            ->take(8);

        $people = Customer::query()->whereKey($top->keys()->map(fn (mixed $id): int => (int) $id)->all())->get(['id', 'name', 'city'])->keyBy('id');

        return $top
            ->filter(fn (object $row): bool => $people->has((int) $row->customer_id))
            ->map(fn (object $row): array => [
                'id' => (int) $row->customer_id,
                'name' => $people[(int) $row->customer_id]->name,
                'city' => $people[(int) $row->customer_id]->city,
                'orders' => (int) $row->orders,
                'spent' => $withMoney ? (int) $row->spent : null,
            ])
            ->values()
            ->all();
    }

    /**
     * Buyers per month: first-time ones and those who had bought before.
     *
     * @return list<array{key: string, label: string, new: int, returning: int}>
     */
    private function months(CarbonImmutable $now): array
    {
        $start = $now->startOfMonth()->subMonths(self::MONTHS - 1);

        $rows = Order::query()
            ->whereNotNull('customer_id')
            ->whereNotIn('status', OrderStatus::notSold())
            ->where('created_at', '>=', $start)
            ->selectRaw("to_char(date_trunc('month', created_at), 'YYYY-MM') as month, customer_id")
            ->groupByRaw("to_char(date_trunc('month', created_at), 'YYYY-MM'), customer_id")
            ->toBase()
            ->get();

        $firstMonth = $this->buyerStats()->map(fn (array $buyer): string => $buyer['first']->format('Y-m'));
        $points = [];

        for ($month = $start; $month->lte($now); $month = $month->addMonth()) {
            $key = $month->format('Y-m');
            $buyers = $rows->where('month', $key);
            $new = $buyers->filter(fn (object $row): bool => ($firstMonth[(int) $row->customer_id] ?? null) === $key)->count();

            $points[] = [
                'key' => $key,
                'label' => $month->locale(app()->getLocale())->translatedFormat('M'),
                'new' => $new,
                'returning' => $buyers->count() - $new,
            ];
        }

        return $points;
    }

    /**
     * Where buyers of the period live (the city on the order, else on the customer).
     *
     * @return list<array{city: string, buyers: int}>
     */
    private function cities(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return Order::query()
            ->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->whereNotIn('orders.status', OrderStatus::notSold())
            ->whereBetween('orders.created_at', [$from, $to])
            ->selectRaw("coalesce(nullif(trim(orders.city), ''), nullif(trim(customers.city), '')) as place, count(distinct orders.customer_id) as buyers")
            ->whereRaw("coalesce(nullif(trim(orders.city), ''), nullif(trim(customers.city), '')) is not null")
            ->groupByRaw('1')
            ->orderByDesc('buyers')
            ->limit(6)
            ->toBase()
            ->get()
            ->map(fn (object $row): array => ['city' => (string) $row->place, 'buyers' => (int) $row->buyers])
            ->all();
    }

    /**
     * @param  Collection<int, mixed>  $values
     */
    private function mostCommon(Collection $values): ?string
    {
        $value = $values
            ->filter(fn (mixed $value): bool => is_string($value) && $value !== '')
            ->countBy()
            ->sortDesc()
            ->keys()
            ->first();

        return $value !== null ? (string) $value : null;
    }
}
