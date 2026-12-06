<?php

namespace App\Services\Ads;

use App\Enums\ExpenseCategory;
use App\Enums\OrderStatus;
use App\Models\Ad;
use App\Models\AdAccount;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Expense;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Promotion;
use App\Models\Shop;
use App\Models\ShopifyStore;
use App\Models\ShopWebsite;
use App\Services\Posts\PostStats;
use App\Services\Reports\AdInsights;
use App\Services\Reports\CustomerInsights;
use App\Services\Reports\ProductInsights;
use App\Support\ShopMarket;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Everything the marketing advisor reads about the shop: sales by channel, when buyers are active, chats, sales
 * (promotions), posts with how they did, ads, buyers and products. Compact numbers for the last 30 days and the 30
 * before; money in whole units of the shop's currency. Runs in the shop's context. Stock levels are left out on purpose: the advisor never
 * advises on restocking.
 */
class MarketingFacts
{
    /** The days of a day's four-hour blocks, in order. */
    private const HOUR_BLOCKS = ['00-04', '04-08', '08-12', '12-16', '16-20', '20-24'];

    private const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    /** How far back sales (promotions) are looked at. */
    private const PROMOTION_DAYS = 90;

    /** Posts of the last this many days are looked at. */
    private const POST_DAYS = 45;

    private const MAX_POSTS = 15;

    private const MAX_PROMOTIONS = 6;

    public function __construct(
        private AdInsights $adInsights,
        private ProductInsights $productInsights,
        private CustomerInsights $customerInsights,
        private PostStats $postStats,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Shop $shop, CarbonImmutable $now): array
    {
        $from = $now->subDays(ShopAdvisor::DAYS);
        $orders = $this->orders($now->subDays(ShopAdvisor::DAYS * 2), $now);
        $chats = $this->chats($now->subDays(ShopAdvisor::DAYS * 2), $from, $now, $orders);
        $account = AdAccount::query()->first();
        $adReport = $account !== null ? $this->adInsights->build($shop, $account, ShopAdvisor::DAYS, $now) : null;
        $settings = $shop->marketingSettings();

        return [
            'shop' => [
                'name' => $shop->name,
                'type' => $shop->type()->value,
                'city' => $shop->city,
                'country' => ShopMarket::country($shop),
                'currency' => $shop->currency()->value,
                'today' => $now->setTimezone($shop->timezone())->format('Y-m-d').', '.$now->setTimezone($shop->timezone())->format('l'),
                'channels' => $this->channels(),
            ],
            'goal' => array_filter($settings, fn (mixed $value): bool => $value !== null) !== [] ? $settings : null,
            'days' => ShopAdvisor::DAYS,
            'sales' => $this->sales($orders, $from),
            'timing' => $this->timing($orders, $chats['current'], $from),
            'cities' => $this->cities($orders, $from),
            'chats' => $chats['summary'],
            'promotions' => $this->promotions($now),
            'posts' => $this->posts($now),
            'marketingSpend' => [
                'adsExpenses' => $this->adsExpenses($from, $now),
                'adAccountSpend' => $adReport !== null ? round($adReport['summary']['spend'] / 100, 2) : null,
            ],
            'buyers' => $this->buyers($orders, $from, $now),
            'products' => $this->products($shop, $now),
            'ads' => $adReport !== null ? $this->adFacts($adReport, $account) : null,
        ];
    }

    /**
     * The orders of both periods that were not cancelled, one light row each, with what the goods cost.
     *
     * @return Collection<int, array{id: int, customerId: int|null, chatId: int|null, channel: string, status: string, revenue: int, cost: int, city: string|null, at: CarbonImmutable}>
     */
    private function orders(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $costs = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereBetween('orders.created_at', [$from, $to])
            ->selectRaw('order_items.order_id, sum(order_items.qty * order_items.unit_cost) as cost')
            ->groupBy('order_items.order_id')
            ->toBase()
            ->pluck('cost', 'order_id');

        return Order::query()
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->whereBetween('created_at', [$from, $to])
            ->get(['id', 'customer_id', 'chat_conversation_id', 'channel', 'status', 'subtotal', 'discount', 'city', 'created_at'])
            ->map(fn (Order $order): array => [
                'id' => $order->id,
                'customerId' => $order->customer_id,
                'chatId' => $order->chat_conversation_id,
                'channel' => $order->channel->value,
                'status' => $order->status->value,
                'revenue' => $order->subtotal - $order->discount,
                'cost' => (int) ($costs[$order->id] ?? 0),
                'city' => $order->city,
                'at' => CarbonImmutable::instance($order->created_at),
            ]);
    }

    /**
     * Orders that count as sales (not cancelled, not returned).
     *
     * @param  Collection<int, array{id: int, customerId: int|null, chatId: int|null, channel: string, status: string, revenue: int, cost: int, city: string|null, at: CarbonImmutable}>  $orders
     * @return Collection<int, array{id: int, customerId: int|null, chatId: int|null, channel: string, status: string, revenue: int, cost: int, city: string|null, at: CarbonImmutable}>
     */
    private function sold(Collection $orders): Collection
    {
        $notSold = array_map(fn (OrderStatus $status): string => $status->value, OrderStatus::notSold());

        return $orders->reject(fn (array $order): bool => in_array($order['status'], $notSold, true));
    }

    /**
     * @param  Collection<int, array{id: int, customerId: int|null, chatId: int|null, channel: string, status: string, revenue: int, cost: int, city: string|null, at: CarbonImmutable}>  $orders
     * @return array<string, mixed>
     */
    private function sales(Collection $orders, CarbonImmutable $from): array
    {
        $sold = $this->sold($orders);
        $current = $sold->filter(fn (array $order): bool => $order['at']->gte($from));
        $previous = $sold->filter(fn (array $order): bool => $order['at']->lt($from));

        $byChannel = $sold->groupBy('channel')->map(function (Collection $rows, string $channel) use ($from): array {
            $now = $rows->filter(fn (array $order): bool => $order['at']->gte($from));
            $before = $rows->filter(fn (array $order): bool => $order['at']->lt($from));

            return [
                'channel' => $channel,
                'orders' => $now->count(),
                'revenue' => $this->gel((int) $now->sum('revenue')),
                'previousOrders' => $before->count(),
                'previousRevenue' => $this->gel((int) $before->sum('revenue')),
            ];
        })->sortByDesc('revenue')->values()->all();

        return [
            'current' => $this->totals($current),
            'previous' => $this->totals($previous),
            'byChannel' => $byChannel,
        ];
    }

    /**
     * @param  Collection<int, array{id: int, customerId: int|null, chatId: int|null, channel: string, status: string, revenue: int, cost: int, city: string|null, at: CarbonImmutable}>  $sold
     * @return array{orders: int, revenue: float, profit: float, averageOrder: float}
     */
    private function totals(Collection $sold): array
    {
        $revenue = (int) $sold->sum('revenue');

        return [
            'orders' => $sold->count(),
            'revenue' => $this->gel($revenue),
            'profit' => $this->gel($revenue - (int) $sold->sum('cost')),
            'averageOrder' => $sold->isNotEmpty() ? $this->gel(intdiv($revenue, $sold->count())) : 0.0,
        ];
    }

    /**
     * When buyers order and write: by weekday and by four-hour block of the day (the shop's time zone).
     *
     * @param  Collection<int, array{id: int, customerId: int|null, chatId: int|null, channel: string, status: string, revenue: int, cost: int, city: string|null, at: CarbonImmutable}>  $orders
     * @param  Collection<int, CarbonImmutable>  $chatTimes
     * @return array<string, array<string, int>>
     */
    private function timing(Collection $orders, Collection $chatTimes, CarbonImmutable $from): array
    {
        $orderTimes = $this->sold($orders)->filter(fn (array $order): bool => $order['at']->gte($from))->pluck('at');

        return [
            'ordersByWeekday' => $this->byWeekday($orderTimes),
            'ordersByHour' => $this->byHour($orderTimes),
            'chatsByWeekday' => $this->byWeekday($chatTimes),
            'chatsByHour' => $this->byHour($chatTimes),
        ];
    }

    /**
     * @param  Collection<int, CarbonImmutable>  $times
     * @return array<string, int>
     */
    private function byWeekday(Collection $times): array
    {
        $counts = $times->countBy(fn (CarbonImmutable $time): string => $time->format('D'));

        return collect(self::WEEKDAYS)->mapWithKeys(fn (string $day): array => [$day => (int) ($counts[$day] ?? 0)])->all();
    }

    /**
     * @param  Collection<int, CarbonImmutable>  $times
     * @return array<string, int>
     */
    private function byHour(Collection $times): array
    {
        $counts = $times->countBy(fn (CarbonImmutable $time): int => intdiv($time->hour, 4));

        return collect(self::HOUR_BLOCKS)->mapWithKeys(fn (string $block, int $index): array => [$block => (int) ($counts[$index] ?? 0)])->all();
    }

    /**
     * @param  Collection<int, array{id: int, customerId: int|null, chatId: int|null, channel: string, status: string, revenue: int, cost: int, city: string|null, at: CarbonImmutable}>  $orders
     * @return list<array{city: string, orders: int, revenue: float}>
     */
    private function cities(Collection $orders, CarbonImmutable $from): array
    {
        return $this->sold($orders)
            ->filter(fn (array $order): bool => $order['at']->gte($from) && trim((string) $order['city']) !== '')
            ->groupBy(fn (array $order): string => trim((string) $order['city']))
            ->map(fn (Collection $rows, string $city): array => ['city' => $city, 'orders' => $rows->count(), 'revenue' => $this->gel((int) $rows->sum('revenue'))])
            ->sortByDesc('orders')
            ->take(6)
            ->values()
            ->all();
    }

    /**
     * The chats of both periods: counts by channel and topic, and how many came from ads and became orders.
     *
     * @param  Collection<int, array{id: int, customerId: int|null, chatId: int|null, channel: string, status: string, revenue: int, cost: int, city: string|null, at: CarbonImmutable}>  $orders
     * @return array{summary: array<string, mixed>, current: Collection<int, CarbonImmutable>}
     */
    private function chats(CarbonImmutable $previousFrom, CarbonImmutable $from, CarbonImmutable $now, Collection $orders): array
    {
        $all = ChatConversation::query()
            ->whereBetween('created_at', [$previousFrom, $now])
            ->get(['id', 'channel', 'intent', 'ad_external_id', 'created_at']);
        $current = $all->filter(fn (ChatConversation $chat): bool => $chat->created_at->gte($from))->values();
        $withOrder = $this->sold($orders)->pluck('chatId')->filter()->flip();
        $hasOrder = fn (ChatConversation $chat): bool => $withOrder->has($chat->id);
        $fromAds = $current->filter(fn (ChatConversation $chat): bool => $chat->ad_external_id !== null);
        $organic = $current->filter(fn (ChatConversation $chat): bool => $chat->ad_external_id === null);

        return [
            'summary' => [
                'total' => $current->count(),
                'previousTotal' => $all->count() - $current->count(),
                'byChannel' => $current->groupBy(fn (ChatConversation $chat): string => $chat->channel->value)
                    ->map(fn (Collection $chats, string $channel): array => ['channel' => $channel, 'chats' => $chats->count(), 'withOrder' => $chats->filter($hasOrder)->count()])
                    ->sortByDesc('chats')->values()->all(),
                'topics' => $current->countBy(fn (ChatConversation $chat): string => $chat->intent->value)->sortDesc()->all(),
                'fromAds' => ['chats' => $fromAds->count(), 'withOrder' => $fromAds->filter($hasOrder)->count()],
                'organic' => ['chats' => $organic->count(), 'withOrder' => $organic->filter($hasOrder)->count()],
            ],
            'current' => $current->map(fn (ChatConversation $chat): CarbonImmutable => CarbonImmutable::instance($chat->created_at))->values(),
        ];
    }

    /**
     * Sales and discounts of the last 90 days, with what their products sold during them and in the same number of days
     * before: so it shows whether the sale lifted sales.
     *
     * @return list<array<string, mixed>>
     */
    private function promotions(CarbonImmutable $now): array
    {
        $since = $now->subDays(self::PROMOTION_DAYS);

        return Promotion::query()
            ->with('products:id,name')
            ->where(fn ($query) => $query->whereNull('starts_on')->orWhere('starts_on', '<=', $now->toDateString()))
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $since->toDateString()))
            ->orderByDesc('starts_on')
            ->limit(self::MAX_PROMOTIONS)
            ->get()
            ->map(function (Promotion $promotion) use ($now): array {
                $start = CarbonImmutable::instance($promotion->starts_on ?? $promotion->created_at)->startOfDay();
                $end = $promotion->ends_on !== null ? min(CarbonImmutable::instance($promotion->ends_on)->endOfDay(), $now) : $now;
                $days = max(1, (int) $start->diffInDays($end->startOfDay()) + 1);
                $productIds = $promotion->all_products ? null : $promotion->products->pluck('id')->all();

                return [
                    'name' => $promotion->name,
                    'type' => $promotion->type->value,
                    'startsOn' => $promotion->starts_on?->toDateString(),
                    'endsOn' => $promotion->ends_on?->toDateString(),
                    'state' => $promotion->state(),
                    'products' => $promotion->all_products ? 'all products' : $promotion->products->pluck('name')->take(5)->values()->all(),
                    'during' => ['days' => $days, ...$this->productSales($productIds, $start, $end)],
                    'before' => ['days' => $days, ...$this->productSales($productIds, $start->subDays($days), $start->subSecond())],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Orders, units and revenue (whole units of the shop's currency) of some products (all when null) in a time window.
     *
     * @param  list<int>|null  $productIds
     * @return array{orders: int, units: int, revenue: float}
     */
    private function productSales(?array $productIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($productIds === []) {
            return ['orders' => 0, 'units' => 0, 'revenue' => 0.0];
        }

        $row = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'order_items.variant_id')
            ->whereNotIn('orders.status', array_map(fn (OrderStatus $status): string => $status->value, OrderStatus::notSold()))
            ->whereBetween('orders.created_at', [$from, $to])
            ->when($productIds !== null, fn ($query) => $query->whereIn('product_variants.product_id', $productIds))
            ->selectRaw('count(distinct orders.id) as orders, coalesce(sum(order_items.qty), 0) as units, coalesce(sum(order_items.qty * order_items.unit_price), 0) as revenue')
            ->toBase()
            ->first();

        return ['orders' => (int) ($row->orders ?? 0), 'units' => (int) ($row->units ?? 0), 'revenue' => $this->gel((int) ($row->revenue ?? 0))];
    }

    /**
     * Posts of the last 45 days with how they did (Meta's numbers; a demo account's made-up ones) and the orders of
     * their product in the 7 days before and after.
     *
     * @return list<array<string, mixed>>
     */
    private function posts(CarbonImmutable $now): array
    {
        return Post::query()
            ->with(['product:id,name', 'targets.channelConnection'])
            ->whereNotNull('published_at')
            ->whereBetween('published_at', [$now->subDays(self::POST_DAYS), $now])
            ->orderByDesc('published_at')
            ->limit(self::MAX_POSTS)
            ->get()
            ->map(function (Post $post) use ($now): array {
                $at = CarbonImmutable::instance($post->published_at);

                return [
                    'id' => $post->id,
                    'publishedAt' => $at->format('Y-m-d H:i'),
                    'weekday' => $at->format('l'),
                    'format' => $this->format($post),
                    'product' => $post->product?->name,
                    'productId' => $post->product_id,
                    'caption' => mb_substr(trim($post->caption), 0, 100),
                    'metrics' => $this->metrics($post),
                    'productOrders' => $post->product_id !== null ? [
                        'before7' => $this->productSales([$post->product_id], $at->subDays(7), $at)['orders'],
                        'after7' => $this->productSales([$post->product_id], $at, min($at->addDays(7), $now))['orders'],
                    ] : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * video when a video was posted, carousel for several pictures, else photo.
     */
    private function format(Post $post): string
    {
        $media = array_values(array_filter($post->media ?? [], 'is_array'));
        $isVideo = collect($media)->contains(fn (array $item): bool => ($item['type'] ?? null) === 'video' || in_array(strtolower(pathinfo((string) ($item['path'] ?? ''), PATHINFO_EXTENSION)), ['mp4', 'mov'], true));

        return match (true) {
            $isVideo => 'video',
            count($media) > 1 => 'carousel',
            default => 'photo',
        };
    }

    /**
     * What people did with the post, from its first published account. A Meta failure never breaks the advice: no
     * numbers then. A demo account never calls Meta (see PostStats).
     *
     * @return array<string, int>|null
     */
    private function metrics(Post $post): ?array
    {
        $target = $post->targets->first(fn (PostTarget $target): bool => $target->status === PostTarget::PUBLISHED && $target->external_id !== null && $target->channelConnection !== null);

        if ($target === null) {
            return null;
        }

        try {
            $stats = array_filter($this->postStats->for($target->channelConnection, $target->external_id)['stats'], fn (mixed $value): bool => $value !== null);
        } catch (\Throwable) {
            return null;
        }

        return $stats !== [] ? $stats : null;
    }

    private function adsExpenses(CarbonImmutable $from, CarbonImmutable $to): float
    {
        return $this->gel((int) Expense::query()
            ->where('category', ExpenseCategory::Ads->value)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->sum('amount'));
    }

    /**
     * @return array{connected: list<string>, hasWebsite: bool, hasShopify: bool}
     */
    private function channels(): array
    {
        return [
            'connected' => ChannelConnection::query()->where('status', ChannelConnection::STATUS_ACTIVE)->pluck('provider')->map(fn (mixed $provider): string => $provider->value)->unique()->values()->all(),
            'hasWebsite' => ShopWebsite::query()->get()->contains(fn (ShopWebsite $website): bool => $website->isPublic()),
            'hasShopify' => ShopifyStore::query()->exists(),
        ];
    }

    /**
     * Buyer groups, plus how many of the period's buyers are new or came back, and returns.
     *
     * @param  Collection<int, array{id: int, customerId: int|null, chatId: int|null, channel: string, status: string, revenue: int, cost: int, city: string|null, at: CarbonImmutable}>  $orders
     * @return array<string, mixed>
     */
    private function buyers(Collection $orders, CarbonImmutable $from, CarbonImmutable $now): array
    {
        $overview = $this->customerInsights->overview(ShopAdvisor::DAYS, true, $now);
        $current = $orders->filter(fn (array $order): bool => $order['at']->gte($from));
        $sold = $this->sold($current);
        $buyerIds = $sold->pluck('customerId')->filter()->unique()->values();
        $earlier = $buyerIds->isEmpty() ? collect() : Order::query()
            ->whereIn('customer_id', $buyerIds->all())
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->where('created_at', '<', $from)
            ->distinct()
            ->pluck('customer_id')
            ->flip();
        $returningOrders = $sold->filter(fn (array $order): bool => $order['customerId'] !== null && $earlier->has($order['customerId']));
        $returned = $current->where('status', OrderStatus::Returned->value)->count();

        return [
            'summary' => $this->money(collect($overview['summary'])->only(['buyers', 'repeatRate', 'spentPerBuyer', 'potential'])->all(), ['spentPerBuyer']),
            'segments' => $overview['segments'],
            'newBuyers' => $buyerIds->count() - $returningOrders->pluck('customerId')->unique()->count(),
            'returningBuyers' => $returningOrders->pluck('customerId')->unique()->count(),
            'ordersFromReturningBuyers' => $returningOrders->count(),
            'returnedOrders' => $returned,
            'returnRate' => $current->isNotEmpty() ? round($returned / $current->count() * 100, 1) : 0.0,
        ];
    }

    /**
     * The product reports the advisor uses. Stock is not among them: no restock advice.
     *
     * @return array<string, mixed>
     */
    private function products(Shop $shop, CarbonImmutable $now): array
    {
        $products = $this->productInsights->build($shop, ShopAdvisor::DAYS, true, $now);

        return [
            'summary' => $this->money(collect($products['summary'])->only(['unitsSold', 'productsSold', 'revenue', 'profit', 'returnRate'])->all(), ['revenue', 'profit']),
            'bestSellers' => $this->rows($products['bestSellers'], ['id', 'name', 'qty', 'orders', 'revenue', 'profit'], ['revenue', 'profit']),
            'askedButNotBought' => $this->rows($products['interest'], ['id', 'name', 'views', 'chats', 'orders', 'conversion']),
            'notSelling' => [
                'days' => $products['unsold']['days'],
                'count' => $products['unsold']['count'],
                'items' => $this->rows($products['unsold']['items'], ['id', 'name', 'daysSinceSale']),
            ],
            'mostReturned' => $this->rows($products['returns'], ['id', 'name', 'returned', 'sold', 'rate']),
            'margins' => $this->rows($products['margins'] ?? [], ['id', 'name', 'qty', 'profit', 'margin'], ['profit']),
        ];
    }

    /**
     * The ads of the period with the audience and text of each, and the campaigns (ad spend in the account's currency).
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function adFacts(array $report, AdAccount $account): array
    {
        $money = ['spend', 'costPerMessage', 'revenue'];
        $details = Ad::query()->where('ad_account_id', $account->id)->get(['id', 'adset_name', 'body'])->keyBy('id');

        return [
            'currency' => $report['account']['currency'],
            'summary' => $this->money($report['summary'], $money),
            'ads' => collect($this->rowsOf($report['ads']))->take(15)->map(fn (array $ad): array => [
                ...$this->money(collect($ad)->only(['id', 'name', 'campaign', 'status', 'spend', 'impressions', 'clicks', 'clickRate', 'engagements', 'messages', 'costPerMessage', 'chats', 'orders', 'revenue', 'returnOnSpend'])->all(), $money),
                'productId' => $ad['product']['id'] ?? null,
                'product' => $ad['product']['name'] ?? null,
                'audience' => $details->get($ad['id'])?->adset_name,
                'text' => ($body = $details->get($ad['id'])?->body) !== null ? mb_substr(trim($body), 0, 150) : null,
            ])->values()->all(),
            'highlights' => $report['highlights'],
            'campaigns' => collect($this->rowsOf($report['campaigns']))->take(8)->map(fn (array $campaign): array => $this->money(collect($campaign)->only(['name', 'running', 'spend', 'messages', 'orders', 'revenue'])->all(), $money))->values()->all(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $keep
     * @param  list<string>  $money
     * @return list<array<string, mixed>>
     */
    private function rows(array $rows, array $keep, array $money = []): array
    {
        return collect($this->rowsOf($rows))->take(10)->map(fn (array $row): array => $this->money(collect($row)->only($keep)->all(), $money))->values()->all();
    }

    /**
     * Minor units (tetri / cents) to whole units, for the keys given.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function money(array $values, array $keys): array
    {
        foreach ($keys as $key) {
            if (is_int($values[$key] ?? null)) {
                $values[$key] = $this->gel($values[$key]);
            }
        }

        return $values;
    }

    private function gel(int $tetri): float
    {
        return round($tetri / 100, 2);
    }

    /**
     * The rows of a report list (anything else in it is skipped).
     *
     * @return list<array<string, mixed>>
     */
    private function rowsOf(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
