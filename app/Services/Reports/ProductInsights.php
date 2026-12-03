<?php

namespace App\Services\Reports;

use App\Enums\OrderStatus;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Services\Catalog\ProductService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What sells, what earns, what people look at but don't buy, what comes back, what runs out and what sits on the
 * shelf. Run with the shop selected (queries are tenant-scoped).
 *
 * Definitions:
 * - Sold: items on orders taken in the period, except cancelled and returned orders (open orders count: a buying
 *   decision needs today's demand, not only what was delivered).
 * - Revenue: item prices × quantity, before order-wide discounts. Profit: revenue − the cost price copied onto each line.
 * - Interest: product page views on the shop's website + chats that asked about the product.
 * - Returned: items on orders that ended as returned, taken in the period.
 */
class ProductInsights
{
    /** Periods the page offers, in days. */
    public const RANGES = [30, 90, 365];

    /** How far back the sales pace for "runs out in" is measured. */
    private const PACE_DAYS = 30;

    /** @var Collection<int, Product>|null */
    private ?Collection $products = null;

    /**
     * @return array<string, mixed>
     */
    public function build(Shop $shop, int $days, bool $withMoney, CarbonImmutable $now): array
    {
        $from = $now->subDays($days - 1)->startOfDay();
        $sales = $this->sales($from, $now);
        $returns = $this->returnedUnits($from, $now);
        $interest = $this->interest($shop, $from, $now);

        $soldUnits = (int) $sales->sum('qty');
        $returnedUnits = array_sum($returns);
        $revenue = (int) $sales->sum('revenue');

        return [
            'days' => $days,
            'summary' => [
                'unitsSold' => $soldUnits,
                'productsSold' => $sales->count(),
                'revenue' => $withMoney ? $revenue : null,
                'profit' => $withMoney ? $revenue - (int) $sales->sum('cost') : null,
                'returnRate' => $soldUnits + $returnedUnits > 0 ? round($returnedUnits / ($soldUnits + $returnedUnits) * 100, 1) : 0.0,
            ],
            'bestSellers' => $this->bestSellers($sales, $withMoney),
            'margins' => $withMoney ? $this->margins($sales) : null,
            'noCostCount' => $withMoney ? $this->catalog()->where('is_active', true)->where('cost_price', 0)->count() : null,
            'interest' => $this->interestWithoutSales($interest, $sales),
            'hasWebsiteViews' => collect($interest)->sum('views') > 0,
            'returns' => $this->mostReturned($returns, $sales),
            'lowStock' => $this->lowStock($now),
            'unsold' => $this->unsold($now, $withMoney),
            'categories' => $this->categories($sales, $withMoney),
        ];
    }

    /**
     * Sales per product in the period. Lines whose variant was deleted keep their name and count on their own.
     *
     * @return Collection<int, array{productId: int|null, name: string, qty: int, revenue: int, cost: int, fullyCosted: bool, orders: int}>
     */
    private function sales(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'order_items.variant_id')
            ->whereNotIn('orders.status', OrderStatus::notSold())
            ->whereBetween('orders.created_at', [$from, $to])
            ->selectRaw('product_variants.product_id, max(order_items.product_name) as name, sum(order_items.qty) as qty,
                sum(order_items.qty * order_items.unit_price) as revenue, sum(order_items.qty * order_items.unit_cost) as cost,
                bool_and(order_items.unit_cost > 0) as fully_costed, count(distinct orders.id) as orders')
            ->groupByRaw('product_variants.product_id, case when product_variants.product_id is null then order_items.product_name end')
            ->toBase()
            ->get()
            ->map(fn (object $row): array => [
                'productId' => $row->product_id !== null ? (int) $row->product_id : null,
                'name' => (string) $row->name,
                'qty' => (int) $row->qty,
                'revenue' => (int) $row->revenue,
                'cost' => (int) $row->cost,
                'fullyCosted' => (bool) $row->fully_costed,
                'orders' => (int) $row->orders,
            ]);
    }

    /**
     * Units returned per product in the period.
     *
     * @return array<int, int>
     */
    private function returnedUnits(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('product_variants', 'product_variants.id', '=', 'order_items.variant_id')
            ->where('orders.status', OrderStatus::Returned)
            ->whereBetween('orders.created_at', [$from, $to])
            ->selectRaw('product_variants.product_id, sum(order_items.qty) as qty')
            ->groupBy('product_variants.product_id')
            ->pluck('qty', 'product_id')
            ->map(fn (mixed $qty): int => (int) $qty)
            ->all();
    }

    /**
     * Website product page views and chats that asked about each product in the period.
     *
     * @return array<int, array{views: int, chats: int}>
     */
    private function interest(Shop $shop, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $result = [];

        $views = DB::table('product_views')
            ->where('shop_id', $shop->id)
            ->whereBetween('viewed_on', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('product_id, sum(views) as views')
            ->groupBy('product_id')
            ->pluck('views', 'product_id');

        foreach ($views as $productId => $count) {
            $result[(int) $productId] = ['views' => (int) $count, 'chats' => 0];
        }

        // A chat counts once per product, whether the product came up in the order it worked out or in a message
        // (a shared post, a photo, a website link).
        $chats = DB::select(<<<'SQL'
            select product_id, count(distinct chat_id) as chats from (
                select c.id as chat_id, (item->>'productId')::bigint as product_id
                from chat_conversations c
                cross join lateral jsonb_array_elements(
                    case when jsonb_typeof(c.extracted::jsonb->'items') = 'array' then c.extracted::jsonb->'items' else '[]'::jsonb end
                ) as item
                where c.shop_id = ? and coalesce(c.last_message_at, c.created_at) between ? and ? and (item->>'productId') ~ '^[0-9]+$'
                union all
                select c.id as chat_id, (mentioned #>> '{}')::bigint as product_id
                from chat_conversations c
                cross join lateral jsonb_path_query(c.messages::jsonb, '$[*].productIds[*]') as mentioned
                where c.shop_id = ? and coalesce(c.last_message_at, c.created_at) between ? and ? and jsonb_typeof(mentioned) = 'number'
            ) mentions
            group by product_id
            SQL, [$shop->id, $from, $to, $shop->id, $from, $to]);

        foreach ($chats as $row) {
            $productId = (int) $row->product_id;
            $result[$productId] = ['views' => $result[$productId]['views'] ?? 0, 'chats' => (int) $row->chats];
        }

        return $result;
    }

    /**
     * @param  Collection<int, array{productId: int|null, name: string, qty: int, revenue: int, cost: int, fullyCosted: bool, orders: int}>  $sales
     * @return list<array<string, mixed>>
     */
    private function bestSellers(Collection $sales, bool $withMoney): array
    {
        return $sales
            ->sortBy([['qty', 'desc'], ['revenue', 'desc']])
            ->take(10)
            ->map(fn (array $row): array => [
                ...$this->product($row['productId'], $row['name']),
                'qty' => $row['qty'],
                'orders' => $row['orders'],
                'revenue' => $withMoney ? $row['revenue'] : null,
                'profit' => $withMoney && $row['fullyCosted'] ? $row['revenue'] - $row['cost'] : null,
            ])
            ->values()
            ->all();
    }

    /**
     * Products that keep the most of each sale. Only lines with a cost price count: without one the margin is made up.
     *
     * @param  Collection<int, array{productId: int|null, name: string, qty: int, revenue: int, cost: int, fullyCosted: bool, orders: int}>  $sales
     * @return list<array<string, mixed>>
     */
    private function margins(Collection $sales): array
    {
        return $sales
            ->filter(fn (array $row): bool => $row['fullyCosted'] && $row['revenue'] > 0)
            ->map(fn (array $row): array => [
                ...$this->product($row['productId'], $row['name']),
                'qty' => $row['qty'],
                'profit' => $row['revenue'] - $row['cost'],
                'margin' => round(($row['revenue'] - $row['cost']) / $row['revenue'] * 100, 1),
            ])
            ->sortBy([['margin', 'desc'], ['profit', 'desc']])
            ->take(8)
            ->values()
            ->all();
    }

    /**
     * Products people look at and ask about but rarely buy: worth a better photo, price or answer.
     *
     * @param  array<int, array{views: int, chats: int}>  $interest
     * @param  Collection<int, array{productId: int|null, name: string, qty: int, revenue: int, cost: int, fullyCosted: bool, orders: int}>  $sales
     * @return list<array<string, mixed>>
     */
    private function interestWithoutSales(array $interest, Collection $sales): array
    {
        $minimum = (int) config('businessos.insights.interest_min');
        $soldBy = $sales->whereNotNull('productId')->keyBy('productId');
        $rows = [];

        foreach ($interest as $productId => $counts) {
            $product = $this->catalog()->get($productId);
            $total = $counts['views'] + $counts['chats'];
            $orders = (int) ($soldBy->get($productId)['orders'] ?? 0);

            // Fewer than one order per four people interested.
            if ($product === null || $total < $minimum || $orders * 4 >= $total) {
                continue;
            }

            $rows[] = [
                ...$this->product($productId, $product->name),
                'views' => $counts['views'],
                'chats' => $counts['chats'],
                'orders' => $orders,
                'sold' => (int) ($soldBy->get($productId)['qty'] ?? 0),
                'conversion' => round($orders / $total * 100, 1),
                'interest' => $total,
            ];
        }

        return collect($rows)->sortByDesc('interest')->take(8)->map(fn (array $row): array => collect($row)->except('interest')->all())->values()->all();
    }

    /**
     * @param  array<int, int>  $returns
     * @param  Collection<int, array{productId: int|null, name: string, qty: int, revenue: int, cost: int, fullyCosted: bool, orders: int}>  $sales
     * @return list<array<string, mixed>>
     */
    private function mostReturned(array $returns, Collection $sales): array
    {
        $soldBy = $sales->whereNotNull('productId')->keyBy('productId');

        return collect($returns)
            ->map(function (int $returned, int $productId) use ($soldBy): array {
                $sold = (int) ($soldBy->get($productId)['qty'] ?? 0);

                return [
                    ...$this->product($productId, $this->catalog()->get($productId)->name ?? '—'),
                    'returned' => $returned,
                    'sold' => $sold,
                    'rate' => round($returned / ($returned + $sold) * 100, 1),
                ];
            })
            ->sortBy([['returned', 'desc'], ['rate', 'desc']])
            ->take(6)
            ->values()
            ->all();
    }

    /**
     * Sizes/colors at or under the low-stock line, fastest sellers first, with how long the rest should last.
     *
     * @return list<array<string, mixed>>
     */
    private function lowStock(CarbonImmutable $now): array
    {
        $threshold = (int) config('businessos.stock.low_threshold');

        $variants = ProductVariant::query()
            ->whereIn('product_id', Product::query()->where('is_active', true)->select('id'))
            ->where('stock_qty', '<=', $threshold)
            ->get();

        if ($variants->isEmpty()) {
            return [];
        }

        $paceFrom = $now->subDays(self::PACE_DAYS);
        $sold = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('order_items.variant_id', $variants->modelKeys())
            ->whereNotIn('orders.status', OrderStatus::notSold())
            ->where('orders.created_at', '>=', $paceFrom)
            ->selectRaw('order_items.variant_id, sum(order_items.qty) as qty')
            ->groupBy('order_items.variant_id')
            ->pluck('qty', 'variant_id');

        return $variants
            ->map(function (ProductVariant $variant) use ($sold): array {
                $recent = (int) ($sold[$variant->id] ?? 0);
                $stock = max(0, $variant->stock_qty);
                $perDay = $recent / self::PACE_DAYS;

                return [
                    ...$this->product($variant->product_id, $this->catalog()->get($variant->product_id)->name ?? '—'),
                    'variantId' => $variant->id,
                    'variant' => collect([$variant->size, $variant->color])->filter(fn (?string $part): bool => $part !== null && $part !== '')->implode(' · '),
                    'stock' => $stock,
                    'soldRecently' => $recent,
                    'daysLeft' => $stock > 0 && $perDay > 0 ? (int) floor($stock / $perDay) : null,
                ];
            })
            // Sold out but still wanted first, then whatever runs out soonest, then the quiet ones.
            ->sortBy([
                fn (array $a, array $b): int => ($b['stock'] === 0 && $b['soldRecently'] > 0) <=> ($a['stock'] === 0 && $a['soldRecently'] > 0),
                fn (array $a, array $b): int => ($a['daysLeft'] ?? PHP_INT_MAX) <=> ($b['daysLeft'] ?? PHP_INT_MAX),
                ['soldRecently', 'desc'],
                ['stock', 'asc'],
            ])
            ->take(12)
            ->values()
            ->all();
    }

    /**
     * In stock but not ordered for a while (products added recently are left out: they haven't had the chance).
     *
     * @return array{days: int, count: int, stockValue: int|null, items: list<array<string, mixed>>}
     */
    private function unsold(CarbonImmutable $now, bool $withMoney): array
    {
        $days = (int) config('businessos.insights.unsold_days');
        $since = $now->subDays($days);

        $lastSold = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('product_variants', 'product_variants.id', '=', 'order_items.variant_id')
            ->whereNotIn('orders.status', OrderStatus::notSold())
            ->selectRaw('product_variants.product_id, max(orders.created_at) as last_sold')
            ->groupBy('product_variants.product_id')
            ->pluck('last_sold', 'product_id');

        $stock = ProductVariant::query()
            ->selectRaw('product_id, sum(greatest(stock_qty, 0)) as stock')
            ->groupBy('product_id')
            ->pluck('stock', 'product_id');

        $rows = $this->catalog()
            ->filter(fn (Product $product): bool => $product->is_active && $product->created_at->lt($since) && (int) ($stock[$product->id] ?? 0) > 0)
            ->filter(fn (Product $product): bool => ! isset($lastSold[$product->id]) || CarbonImmutable::parse((string) $lastSold[$product->id])->lt($since))
            ->map(function (Product $product) use ($lastSold, $stock, $now, $withMoney): array {
                $last = isset($lastSold[$product->id]) ? CarbonImmutable::parse((string) $lastSold[$product->id]) : null;
                $units = (int) ($stock[$product->id] ?? 0);

                return [
                    ...$this->product($product->id, $product->name),
                    'stock' => $units,
                    'daysSinceSale' => $last !== null ? (int) $last->diffInDays($now) : null,
                    'stockValue' => $withMoney ? $units * $product->cost_price : null,
                ];
            });

        $sorted = $withMoney ? $rows->sortByDesc('stockValue') : $rows->sortByDesc('stock');

        return [
            'days' => $days,
            'count' => $rows->count(),
            'stockValue' => $withMoney ? (int) $rows->sum('stockValue') : null,
            'items' => $sorted->take(10)->values()->all(),
        ];
    }

    /**
     * @param  Collection<int, array{productId: int|null, name: string, qty: int, revenue: int, cost: int, fullyCosted: bool, orders: int}>  $sales
     * @return list<array{category: string|null, qty: int, revenue: int|null}>
     */
    private function categories(Collection $sales, bool $withMoney): array
    {
        return $sales
            ->groupBy(fn (array $row): string => (string) ($row['productId'] !== null ? $this->catalog()->get($row['productId'])?->category : null))
            ->map(fn (Collection $rows, string $category): array => [
                'category' => $category !== '' ? $category : null,
                'qty' => (int) $rows->sum('qty'),
                'revenue' => $withMoney ? (int) $rows->sum('revenue') : null,
            ])
            ->sortByDesc($withMoney ? 'revenue' : 'qty')
            ->values()
            ->all();
    }

    /**
     * The shop's products (deleted ones are not here: their old sales show by name only).
     *
     * @return Collection<int, Product>
     */
    private function catalog(): Collection
    {
        return $this->products ??= Product::query()->get(['id', 'name', 'category', 'cost_price', 'sell_price', 'image_path', 'is_active', 'created_at'])->keyBy('id');
    }

    /**
     * How a product appears in every list: its current name, photo and a link when it still exists.
     *
     * @return array{id: int|null, name: string, category: string|null, imageUrl: string|null, exists: bool}
     */
    private function product(?int $productId, string $fallbackName): array
    {
        $product = $productId !== null ? $this->catalog()->get($productId) : null;

        return [
            'id' => $product?->id,
            'name' => $product->name ?? $fallbackName,
            'category' => $product?->category,
            'imageUrl' => $product !== null ? ProductService::imageUrl($product) : null,
            'exists' => $product !== null,
        ];
    }
}
