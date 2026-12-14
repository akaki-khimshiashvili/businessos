<?php

namespace App\Services\Reports;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RecurringExpense;
use App\Models\Shop;
use App\Models\StockRequest;
use App\Services\Assistant\AssistantAllowance;
use App\Services\Chat\ChatPresenter;
use App\Services\Money\FinanceReport;
use App\Services\Orders\OrderPresenter;
use App\Support\Dates;
use App\Support\ShopTime;
use Carbon\CarbonImmutable;

/**
 * The owner's Home screen: what waits for them, how today is going and the general state of the shop.
 * Includes money, so it is for owners only. Run with the shop selected. Amounts are in tetri.
 */
class HomeOverview
{
    private const LIST_LENGTH = 5;

    private const CHART_DAYS = 7;

    public function __construct(
        private FinanceReport $finance,
        private OrderPresenter $orders,
        private ChatPresenter $chats,
        private AssistantAllowance $allowance,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(Shop $shop): array
    {
        // "Today" is the shop's own day; stored timestamps are in the app's time zone.
        $today = CarbonImmutable::instance(ShopTime::now($shop))->startOfDay();
        $todayStart = $today->setTimezone(config('app.timezone'));
        $week = $this->week($shop, $today);

        return [
            'date' => $today->locale(app()->getLocale())->translatedFormat('l, j F'),
            'hour' => (int) ShopTime::now($shop)->format('G'),
            'todo' => $this->todo($shop),
            'today' => [
                'orders' => $week[self::CHART_DAYS - 1]['orders'],
                'ordersYesterday' => $week[self::CHART_DAYS - 2]['orders'],
                'sales' => $week[self::CHART_DAYS - 1]['sales'],
                'newCustomers' => Customer::query()->where('created_at', '>=', $todayStart)->count(),
                ...$this->messagesSince($todayStart),
            ],
            'week' => $week,
            'month' => $this->month(),
            'orders' => Order::query()->with(['customer', 'items'])->latest()->latest('id')->limit(self::LIST_LENGTH)->get()
                ->map(fn (Order $order): array => $this->orders->listItem($order))
                ->all(),
            'chats' => $this->waitingChats($shop),
            'stock' => $this->stock(),
            'payments' => $this->paymentsDue($today),
            'ai' => [
                'enabled' => $shop->aiRepliesEnabled(),
                'used' => $this->allowance->used($shop),
                'limit' => $shop->aiRepliesPerMonth(),
            ],
        ];
    }

    /**
     * @return array{newOrders: int, confirmed: int, packed: int, withCourier: int, chatsWaiting: int}
     */
    private function todo(Shop $shop): array
    {
        $byStatus = Order::query()
            ->whereIn('status', OrderStatus::open())
            ->toBase()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return [
            'newOrders' => (int) ($byStatus[OrderStatus::New->value] ?? 0),
            'confirmed' => (int) ($byStatus[OrderStatus::Confirmed->value] ?? 0),
            'packed' => (int) ($byStatus[OrderStatus::Packed->value] ?? 0),
            'withCourier' => (int) ($byStatus[OrderStatus::Sent->value] ?? 0),
            'chatsWaiting' => ChatConversation::query()->waitingForTeam($shop->aiRepliesEnabled())->count(),
        ];
    }

    /**
     * Messages that arrived from buyers, and the answers the AI assistant sent, since the given moment.
     *
     * @return array{buyerMessages: int, aiReplies: int}
     */
    private function messagesSince(CarbonImmutable $since): array
    {
        $counts = ['buyerMessages' => 0, 'aiReplies' => 0];
        $from = $since->getTimestamp();

        // Messages live inside their chat, so only chats active since then are read.
        foreach (ChatConversation::query()->where('last_message_at', '>=', $since)->select(['id', 'messages'])->lazyById(100) as $conversation) {
            foreach ($conversation->messages as $message) {
                if (! isset($message['at']) || strtotime((string) $message['at']) < $from) {
                    continue;
                }

                if (! $message['fromShop']) {
                    $counts['buyerMessages']++;
                } elseif (($message['byAssistant'] ?? false) === true) {
                    $counts['aiReplies']++;
                }
            }
        }

        return $counts;
    }

    /**
     * Orders taken on each of the last days, oldest first (cancelled ones aside).
     *
     * @return list<array{key: string, label: string, orders: int, sales: int}>
     */
    private function week(Shop $shop, CarbonImmutable $today): array
    {
        $first = $today->subDays(self::CHART_DAYS - 1);

        $byDay = Order::query()
            ->where('created_at', '>=', $first->setTimezone(config('app.timezone')))
            ->where('status', '!=', OrderStatus::Cancelled)
            ->get(['id', 'created_at', 'total'])
            ->groupBy(fn (Order $order): string => ShopTime::local($order->created_at, $shop)->toDateString());

        $days = [];

        for ($index = 0; $index < self::CHART_DAYS; $index++) {
            $day = $first->addDays($index);
            $orders = $byDay->get($day->toDateString());

            $days[] = [
                'key' => $day->toDateString(),
                'label' => $day->locale(app()->getLocale())->translatedFormat('D'),
                'orders' => $orders?->count() ?? 0,
                'sales' => (int) ($orders?->sum('total') ?? 0),
            ];
        }

        return $days;
    }

    /**
     * The calendar month so far, counted as on the Money screen.
     *
     * @return array{label: string, revenue: int, profit: int, delivered: int, withCouriers: int}
     */
    private function month(): array
    {
        [$from, $to] = $this->finance->bounds('month', 0, CarbonImmutable::now());
        $summary = $this->finance->summary($from, $to);

        return [
            'label' => Dates::monthYear($from),
            'revenue' => $summary['revenue'],
            'profit' => $summary['profit'],
            'delivered' => $summary['delivered'],
            'withCouriers' => (int) Order::query()
                ->where('payment_type', PaymentType::Cod)
                ->where('payment_status', PaymentStatus::CodCollectedByCourier)
                ->sum('total'),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function waitingChats(Shop $shop): array
    {
        $conversations = ChatConversation::query()
            ->waitingForTeam($shop->aiRepliesEnabled())
            ->with(['customer', 'channelConnection'])
            ->latest('last_message_at')
            ->latest('id')
            ->limit(self::LIST_LENGTH)
            ->get();

        $this->chats->preload($conversations);

        return $conversations->map(fn (ChatConversation $conversation): array => $this->chats->listItem($conversation))->all();
    }

    /**
     * @return array{soldOut: int, low: int, waitingBuyers: int, items: list<array{id: int, productId: int, name: string, qty: int}>}
     */
    private function stock(): array
    {
        $threshold = (int) config('businessos.stock.low_threshold');
        $running = ProductVariant::query()
            ->whereIn('product_id', Product::query()->where('is_active', true)->select('id'))
            ->where('stock_qty', '<=', $threshold);

        return [
            'soldOut' => (clone $running)->where('stock_qty', '<=', 0)->count(),
            'low' => (clone $running)->where('stock_qty', '>', 0)->count(),
            'waitingBuyers' => StockRequest::query()->whereNull('told_at')->count(),
            'items' => $running->with('product:id,name')->orderBy('stock_qty')->orderBy('id')->limit(self::LIST_LENGTH)->get()
                ->map(fn (ProductVariant $variant): array => [
                    'id' => $variant->id,
                    'productId' => $variant->product_id,
                    'name' => implode(' · ', array_filter([$variant->product->name, $variant->size, $variant->color])),
                    'qty' => max(0, $variant->stock_qty),
                ])
                ->all(),
        ];
    }

    /**
     * Regular costs due today or overdue.
     *
     * @return array{count: int, amount: int}
     */
    private function paymentsDue(CarbonImmutable $today): array
    {
        $due = RecurringExpense::query()
            ->where('is_active', true)
            ->whereDate('next_due_on', '<=', $today->toDateString())
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhereColumn('next_due_on', '<=', 'ends_on'));

        return ['count' => (clone $due)->count(), 'amount' => (int) $due->sum('amount')];
    }
}
