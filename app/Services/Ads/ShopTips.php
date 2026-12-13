<?php

namespace App\Services\Ads;

use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\CustomerSegment;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Shop;
use App\Services\Reports\CustomerInsights;
use App\Services\Reports\ProductInsights;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The few things worth doing now about the shop's products and buyers, each resting on a number from its own orders and
 * chats. Plain rules, no AI: the numbers are exact and cost nothing. Nothing about restocking, and no money figures.
 */
class ShopTips
{
    public const DAYS = 30;

    /** A buyer who asked this long ago and did not order is still worth answering. */
    private const WAITING_DAYS = 7;

    private const MAX_PRODUCTS = 3;

    private const MAX_PEOPLE = 3;

    private const BEST_MIN = 3;

    private const ASKED_MIN = 5;

    /** A product counts as often returned from this many returns, being this share of what left the shop. */
    private const RETURNS_MIN = 2;

    private const RETURNS_RATE = 20;

    public function __construct(private ProductInsights $products, private CustomerInsights $customers) {}

    /**
     * @return array{products: list<array<string, mixed>>, waiting: array{count: int, people: list<array{chatId: int, name: string|null, product: string|null, day: string}>}, slipping: int, loyal: int}
     */
    public function for(Shop $shop, CarbonImmutable $now): array
    {
        $segments = array_column($this->customers->overview(self::DAYS, false, $now)['segments'], 'count', 'segment');

        return [
            'products' => $this->productTips($shop, $now),
            'waiting' => $this->waiting($shop, $now),
            'slipping' => (int) ($segments[CustomerSegment::Slipping->value] ?? 0),
            'loyal' => (int) ($segments[CustomerSegment::Loyal->value] ?? 0),
        ];
    }

    /**
     * The most useful first, one tip per product: asked about but not bought, often returned, not selling, selling best.
     *
     * @return list<array<string, mixed>>
     */
    private function productTips(Shop $shop, CarbonImmutable $now): array
    {
        $insights = $this->products->build($shop, self::DAYS, false, $now);
        // Only what a buyer can order now is worth showing to more buyers.
        $sellable = array_flip(Product::query()
            ->whereKey(array_filter(array_column([...$insights['interest'], ...$insights['bestSellers']], 'id')))
            ->where('is_active', true)
            ->whereHas('variants', fn (Builder $query) => $query->where('stock_qty', '>', 0))
            ->pluck('id')->all());
        $candidates = [];

        // Questions in chats only: page views are not people asking.
        foreach ($insights['interest'] as $row) {
            if (isset($sellable[$row['id']]) && $row['chats'] >= self::ASKED_MIN && $row['chats'] > $row['orders'] * 4) {
                $candidates[] = ['type' => 'asked', 'asked' => $row['chats'], 'bought' => $row['orders']] + $row;
            }
        }

        foreach ($insights['returns'] as $row) {
            if ($row['returned'] >= self::RETURNS_MIN && $row['rate'] >= self::RETURNS_RATE) {
                $candidates[] = ['type' => 'returns', 'returned' => $row['returned'], 'sold' => $row['sold'] + $row['returned']] + $row;
            }
        }

        foreach ($insights['unsold']['items'] as $row) {
            $candidates[] = ['type' => 'unsold', 'days' => $row['daysSinceSale']] + $row;
        }

        // Items typed by hand on an order have no product to post.
        foreach ($insights['bestSellers'] as $row) {
            if (isset($sellable[$row['id']]) && $row['qty'] >= self::BEST_MIN) {
                $candidates[] = ['type' => 'best', 'sold' => $row['qty']] + $row;
            }
        }

        $tips = [];

        foreach ($candidates as $tip) {
            $id = $tip['id'];

            // One tip per product, one of each kind, and only for products that still exist.
            if ($id === null || isset($tips[$id]) || in_array($tip['type'], array_column($tips, 'type'), true)) {
                continue;
            }

            $tips[$id] = [
                'type' => $tip['type'],
                'id' => $id,
                'name' => $tip['name'],
                'imageUrl' => $tip['imageUrl'],
                'asked' => $tip['asked'] ?? null,
                'bought' => $tip['bought'] ?? null,
                'sold' => $tip['sold'] ?? null,
                'returned' => $tip['returned'] ?? null,
                'days' => $tip['days'] ?? null,
            ];

            if (count($tips) === self::MAX_PRODUCTS) {
                break;
            }
        }

        return array_values($tips);
    }

    /**
     * Buyers who asked about an item in the last week and have not ordered: the ones to write to first.
     *
     * @return array{count: int, people: list<array{chatId: int, name: string|null, product: string|null, day: string}>}
     */
    public function waiting(Shop $shop, CarbonImmutable $now): array
    {
        $query = ChatConversation::query()
            ->where('last_buyer_message_at', '>=', $now->subDays(self::WAITING_DAYS))
            ->where('status', '!=', ChatStatus::Done->value)
            ->whereNull('ai_blocked_at')
            ->whereIn('intent', [ChatIntent::Order->value, ChatIntent::Size->value, ChatIntent::Price->value, ChatIntent::Stock->value, ChatIntent::Delivery->value])
            ->whereDoesntHave('order');

        $count = (clone $query)->count();
        $people = $query->with('customer:id,name')->latest('last_buyer_message_at')->limit(self::MAX_PEOPLE)->get()
            ->map(fn (ChatConversation $chat): array => [
                'chatId' => $chat->id,
                'name' => $chat->customer->name ?? $chat->buyer_name,
                'product' => $chat->extracted['items'][0]['name'] ?? null,
                // Written here: browsers have no Georgian month names.
                'day' => (string) $chat->last_buyer_message_at?->setTimezone($shop->timezone())->locale(app()->getLocale())->isoFormat('D MMM'),
            ])->all();

        return ['count' => $count, 'people' => array_values($people)];
    }
}
