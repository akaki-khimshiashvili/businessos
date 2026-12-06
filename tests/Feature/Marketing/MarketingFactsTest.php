<?php

use App\Enums\ChatIntent;
use App\Enums\ExpenseCategory;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Order;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Shop;
use App\Services\Ads\MarketingFacts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Carbon::setTestNow('2026-12-03 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * An order of one unit of the variant (50 lari, costing 20) made this many days before now, at noon.
 */
function marketingOrder(Shop $shop, ProductVariant $variant, int $daysAgo, OrderStatus $status = OrderStatus::Delivered, OrderChannel $channel = OrderChannel::Instagram, array $attributes = []): Order
{
    $order = Order::factory()->create([
        'shop_id' => $shop->id,
        'status' => $status,
        'channel' => $channel,
        'subtotal' => 5000,
        'total' => 5000,
        'created_at' => now()->subDays($daysAgo),
        ...$attributes,
    ]);
    $order->items()->create(['shop_id' => $shop->id, 'variant_id' => $variant->id, 'product_name' => 'Linen shirt', 'qty' => 1, 'unit_price' => 5000, 'unit_cost' => 2000]);

    return $order;
}

/**
 * A shop with a product, orders in both periods, chats, a sale and a published demo post.
 *
 * @return array{0: Shop, 1: Product, 2: array<string, mixed>}
 */
function shopWithMarketingHistory(): array
{
    [, $shop] = ownerWithShop();

    $product = inShop($shop, function () use ($shop) {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Linen shirt', 'cost_price' => 2000, 'sell_price' => 5000]);
        $variant = ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'stock_qty' => 3]);
        $regular = Customer::factory()->create(['shop_id' => $shop->id]);
        $newcomer = Customer::factory()->create(['shop_id' => $shop->id]);

        marketingOrder($shop, $variant, 40, attributes: ['customer_id' => $regular->id]);
        marketingOrder($shop, $variant, 12);
        $linked = marketingOrder($shop, $variant, 8, attributes: ['customer_id' => $newcomer->id]);
        marketingOrder($shop, $variant, 7, channel: OrderChannel::Whatsapp);
        marketingOrder($shop, $variant, 5, attributes: ['customer_id' => $regular->id]);
        marketingOrder($shop, $variant, 3, OrderStatus::Cancelled);
        marketingOrder($shop, $variant, 4, OrderStatus::Returned, OrderChannel::Facebook);

        $adChat = ChatConversation::factory()->create(['shop_id' => $shop->id, 'intent' => ChatIntent::Order, 'ad_external_id' => 'ad-1', 'created_at' => now()->subDays(8)]);
        $linked->forceFill(['chat_conversation_id' => $adChat->id])->save();
        ChatConversation::factory()->create(['shop_id' => $shop->id, 'intent' => ChatIntent::Price, 'created_at' => now()->subDays(3)]);
        ChatConversation::factory()->create(['shop_id' => $shop->id, 'created_at' => now()->subDays(40)]);

        $promotion = Promotion::factory()->create(['shop_id' => $shop->id, 'name' => 'Shirt week', 'all_products' => false, 'starts_on' => now()->subDays(10)->toDateString(), 'ends_on' => now()->subDays(6)->toDateString()]);
        $promotion->products()->attach($product->id);

        $connection = ChannelConnection::factory()->demo()->create(['shop_id' => $shop->id]);
        $post = Post::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'status' => Post::PUBLISHED, 'published_at' => now()->subDays(9), 'caption' => str_repeat('ა', 150)]);
        PostTarget::factory()->create(['post_id' => $post->id, 'channel_connection_id' => $connection->id, 'status' => PostTarget::PUBLISHED, 'external_id' => 'demo-post-1']);

        Expense::factory()->create(['shop_id' => $shop->id, 'category' => ExpenseCategory::Ads, 'amount' => 12000, 'date' => now()->subDays(5)->toDateString()]);
        Expense::factory()->create(['shop_id' => $shop->id, 'category' => ExpenseCategory::Rent, 'amount' => 90000, 'date' => now()->subDays(5)->toDateString()]);

        return $product;
    });

    $facts = inShop($shop, fn () => app(MarketingFacts::class)->build($shop, CarbonImmutable::now()));

    return [$shop, $product, $facts];
}

it('gathers everything the advisor reads', function () {
    [$shop, , $facts] = shopWithMarketingHistory();

    expect($facts)->toHaveKeys(['shop', 'goal', 'days', 'sales', 'timing', 'cities', 'chats', 'promotions', 'posts', 'marketingSpend', 'buyers', 'products', 'ads'])
        ->and($facts['shop'])->toMatchArray(['name' => $shop->name, 'type' => 'other', 'today' => '2026-12-03, Thursday'])
        ->and($facts['shop']['channels'])->toMatchArray(['hasWebsite' => false, 'hasShopify' => false])
        ->and($facts['goal'])->toBeNull()
        ->and($facts['ads'])->toBeNull()
        ->and($facts['timing'])->toHaveKeys(['ordersByWeekday', 'ordersByHour', 'chatsByWeekday', 'chatsByHour'])
        ->and(array_keys($facts['timing']['ordersByHour']))->toBe(['00-04', '04-08', '08-12', '12-16', '16-20', '20-24'])
        ->and(array_keys($facts['timing']['ordersByWeekday']))->toBe(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']);
});

it('has no stock or restock fields', function () {
    [, , $facts] = shopWithMarketingHistory();
    $encoded = json_encode([...$facts, 'chats' => null]);

    expect($facts['products'])->not->toHaveKeys(['runningOut', 'lowStock'])
        ->and($encoded)->not->toContain('runningOut')->not->toContain('stockValue')->not->toContain('"stock"')->not->toContain('stock_qty');
});

it('compares the last 30 days with the 30 before, without cancelled or returned orders', function () {
    [, , $facts] = shopWithMarketingHistory();

    expect($facts['sales']['current'])->toBe(['orders' => 4, 'revenue' => 200.0, 'profit' => 120.0, 'averageOrder' => 50.0])
        ->and($facts['sales']['previous'])->toBe(['orders' => 1, 'revenue' => 50.0, 'profit' => 30.0, 'averageOrder' => 50.0])
        ->and(collect($facts['sales']['byChannel'])->firstWhere('channel', 'instagram'))->toBe(['channel' => 'instagram', 'orders' => 3, 'revenue' => 150.0, 'previousOrders' => 1, 'previousRevenue' => 50.0])
        ->and(collect($facts['sales']['byChannel'])->firstWhere('channel', 'whatsapp')['orders'])->toBe(1)
        ->and($facts['marketingSpend']['adsExpenses'])->toBe(120.0);
});

it('says when buyers order and write, in the shop’s time zone', function () {
    [, , $facts] = shopWithMarketingHistory();

    expect(array_sum($facts['timing']['ordersByWeekday']))->toBe(4)
        ->and($facts['timing']['ordersByHour']['12-16'])->toBe(4)
        ->and(array_sum($facts['timing']['chatsByWeekday']))->toBe(2);
});

it('counts chats by topic, from ads and organic, and which became orders', function () {
    [, , $facts] = shopWithMarketingHistory();

    expect($facts['chats']['total'])->toBe(2)
        ->and($facts['chats']['previousTotal'])->toBe(1)
        ->and($facts['chats']['topics'])->toBe(['order' => 1, 'price' => 1])
        ->and($facts['chats']['fromAds'])->toBe(['chats' => 1, 'withOrder' => 1])
        ->and($facts['chats']['organic'])->toBe(['chats' => 1, 'withOrder' => 0]);
});

it('measures a sale against the same number of days before it', function () {
    [, , $facts] = shopWithMarketingHistory();
    $sale = $facts['promotions'][0];

    expect($sale)->toMatchArray(['name' => 'Shirt week', 'state' => 'ended', 'products' => ['Linen shirt']])
        ->and($sale['during'])->toBe(['days' => 5, 'orders' => 2, 'units' => 2, 'revenue' => 100.0])
        ->and($sale['before'])->toBe(['days' => 5, 'orders' => 1, 'units' => 1, 'revenue' => 50.0]);
});

it('shows each post with its numbers and the orders of its product a week before and after', function () {
    [, $product, $facts] = shopWithMarketingHistory();
    $post = $facts['posts'][0];

    expect($post)->toMatchArray(['format' => 'photo', 'product' => 'Linen shirt', 'productId' => $product->id, 'publishedAt' => '2026-11-24 12:00'])
        ->and(mb_strlen($post['caption']))->toBe(100)
        // A demo account has steady made-up numbers and never calls Meta.
        ->and($post['metrics'])->toHaveKeys(['reach', 'likes'])
        ->and($post['productOrders'])->toBe(['before7' => 1, 'after7' => 3]);
});

it('splits buyers into new and returning, and counts returns', function () {
    [, , $facts] = shopWithMarketingHistory();

    expect($facts['buyers'])->toMatchArray(['newBuyers' => 1, 'returningBuyers' => 1, 'returnedOrders' => 1, 'returnRate' => 20.0]);
});

it('gives no numbers for a post when Meta fails, and still builds the facts', function () {
    [, $shop] = ownerWithShop();
    Http::fake(['*' => Http::response(['error' => ['message' => 'down']], 500)]);

    $facts = inShop($shop, function () use ($shop) {
        $connection = ChannelConnection::factory()->create(['shop_id' => $shop->id]);
        $post = Post::factory()->create(['shop_id' => $shop->id, 'status' => Post::PUBLISHED, 'published_at' => now()->subDays(2), 'media' => [['path' => 'a.mp4', 'type' => 'video', 'width' => 1, 'height' => 1]]]);
        PostTarget::factory()->create(['post_id' => $post->id, 'channel_connection_id' => $connection->id, 'status' => PostTarget::PUBLISHED, 'external_id' => '1789']);

        return app(MarketingFacts::class)->build($shop, CarbonImmutable::now());
    });

    expect($facts['posts'][0])->toMatchArray(['format' => 'video', 'metrics' => null, 'productOrders' => null]);
});
