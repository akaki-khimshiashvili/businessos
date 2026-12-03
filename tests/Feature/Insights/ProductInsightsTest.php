<?php

use App\Enums\OrderStatus;
use App\Models\ChatConversation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShopWebsite;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Carbon::setTestNow('2026-12-03 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A product with one size, created long enough ago to count for "not sold lately".
 */
function catalogItem(Shop $shop, array $attributes = [], int $stock = 10): ProductVariant
{
    return inShop($shop, function () use ($shop, $attributes, $stock) {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'cost_price' => 2000, 'sell_price' => 5000, 'created_at' => now()->subDays(120), ...$attributes]);

        return ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'size' => 'M', 'color' => null, 'stock_qty' => $stock]);
    });
}

/**
 * An order for one line of a variant, taken on the given day.
 */
function soldOn(Shop $shop, ProductVariant $variant, string $day, int $qty = 1, OrderStatus $status = OrderStatus::Delivered, int $price = 5000, int $cost = 2000): Order
{
    return inShop($shop, function () use ($shop, $variant, $day, $qty, $status, $price, $cost) {
        $order = Order::factory()->create(['shop_id' => $shop->id, 'status' => $status, 'subtotal' => $price * $qty, 'total' => $price * $qty + 600, 'created_at' => Carbon::parse($day)]);
        OrderItem::factory()->create([
            'shop_id' => $shop->id, 'order_id' => $order->id, 'variant_id' => $variant->id, 'product_name' => $variant->product->name,
            'qty' => $qty, 'unit_price' => $price, 'unit_cost' => $cost,
        ]);

        return $order;
    });
}

it('ranks best sellers and works out margins, returns and categories for the owner', function () {
    [$owner, $shop] = ownerWithShop();
    $dress = catalogItem($shop, ['name' => 'Dress', 'category' => 'Dresses']);
    $shirt = catalogItem($shop, ['name' => 'Shirt', 'category' => 'Shirts']);

    soldOn($shop, $dress, '2026-11-20', qty: 3);
    soldOn($shop, $dress, '2026-11-25', qty: 1, status: OrderStatus::Returned);
    soldOn($shop, $shirt, '2026-11-28', qty: 2, price: 3000, cost: 600);
    soldOn($shop, $shirt, '2026-11-29', qty: 5, status: OrderStatus::Cancelled);
    soldOn($shop, $dress, '2026-09-01', qty: 9); // before the 30-day period

    $this->actingAs($owner)->get('/products/analytics')->assertInertia(fn (Assert $page) => $page
        ->component('Products/Analytics')
        ->where('products.summary.unitsSold', 5)
        ->where('products.summary.revenue', 3 * 5000 + 2 * 3000)
        ->where('products.summary.profit', 3 * 3000 + 2 * 2400)
        ->where('products.summary.returnRate', round(1 / 6 * 100, 1))
        ->where('products.bestSellers.0.name', 'Dress')
        ->where('products.bestSellers.0.qty', 3)
        ->where('products.bestSellers.0.profit', 9000)
        ->where('products.margins.0.name', 'Shirt')
        ->where('products.margins.0.margin', 80)
        ->where('products.returns.0.name', 'Dress')
        ->where('products.returns.0.returned', 1)
        ->where('products.returns.0.rate', 25)
        ->where('products.categories.0.category', 'Dresses')
        ->where('products.categories.0.revenue', 15000));
});

it('never shows money to staff', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $dress = catalogItem($shop, ['name' => 'Dress']);
    soldOn($shop, $dress, '2026-11-20', qty: 2);

    $this->actingAs($staff)->get('/products/analytics')->assertInertia(fn (Assert $page) => $page
        ->where('products.summary.unitsSold', 2)
        ->where('products.summary.revenue', null)
        ->where('products.summary.profit', null)
        ->where('products.margins', null)
        ->where('products.bestSellers.0.revenue', null)
        ->where('products.unsold.stockValue', null));
});

it('shows a longer period when asked', function () {
    [$owner, $shop] = ownerWithShop();
    $dress = catalogItem($shop);
    soldOn($shop, $dress, '2026-09-20', qty: 4);

    $this->actingAs($owner)->get('/products/analytics?days=90')->assertInertia(fn (Assert $page) => $page
        ->where('products.days', 90)
        ->where('products.summary.unitsSold', 4));

    $this->actingAs($owner)->get('/products/analytics?days=7')->assertInertia(fn (Assert $page) => $page
        ->where('products.days', 30)
        ->where('products.summary.unitsSold', 0));
});

it('lists sizes running low, fastest sellers first, with the days they should last', function () {
    [$owner, $shop] = ownerWithShop();
    $quiet = catalogItem($shop, ['name' => 'Quiet'], stock: 2);
    $fast = catalogItem($shop, ['name' => 'Fast'], stock: 3);
    $gone = catalogItem($shop, ['name' => 'Gone'], stock: 0);
    catalogItem($shop, ['name' => 'Plenty'], stock: 40);

    soldOn($shop, $fast, '2026-11-20', qty: 9, status: OrderStatus::Confirmed);
    soldOn($shop, $gone, '2026-11-21', qty: 1);

    $this->actingAs($owner)->get('/products/analytics')->assertInertia(fn (Assert $page) => $page
        ->has('products.lowStock', 3)
        ->where('products.lowStock.0.name', 'Gone')
        ->where('products.lowStock.0.stock', 0)
        ->where('products.lowStock.1.name', 'Fast')
        ->where('products.lowStock.1.daysLeft', 10)
        ->where('products.lowStock.2.name', 'Quiet')
        ->where('products.lowStock.2.daysLeft', null));
});

it('finds stock that has not sold lately, with what it cost', function () {
    [$owner, $shop] = ownerWithShop();
    $old = catalogItem($shop, ['name' => 'Old coat', 'cost_price' => 10000], stock: 4);
    $selling = catalogItem($shop, ['name' => 'Selling']);
    catalogItem($shop, ['name' => 'Brand new', 'created_at' => now()->subDays(5)]);
    catalogItem($shop, ['name' => 'Never sold'], stock: 1);

    soldOn($shop, $old, '2026-10-01');
    soldOn($shop, $selling, '2026-11-30');

    $this->actingAs($owner)->get('/products/analytics')->assertInertia(fn (Assert $page) => $page
        ->where('products.unsold.count', 2)
        ->where('products.unsold.stockValue', 4 * 10000 + 2000)
        ->where('products.unsold.items.0.name', 'Old coat')
        ->where('products.unsold.items.0.daysSinceSale', 63)
        ->where('products.unsold.items.1.name', 'Never sold')
        ->where('products.unsold.items.1.daysSinceSale', null));
});

it('flags products people view and ask about but rarely buy', function () {
    [$owner, $shop] = ownerWithShop();
    $wanted = catalogItem($shop, ['name' => 'Wanted']);
    $popular = catalogItem($shop, ['name' => 'Popular']);

    DB::table('product_views')->insert([
        ['shop_id' => $shop->id, 'product_id' => $wanted->product_id, 'viewed_on' => '2026-11-30', 'views' => 9],
        ['shop_id' => $shop->id, 'product_id' => $popular->product_id, 'viewed_on' => '2026-11-30', 'views' => 6],
    ]);
    inShop($shop, function () use ($shop, $wanted) {
        // Asked about in the order the chat worked out, and as a shared post in another chat.
        ChatConversation::factory()->create(['shop_id' => $shop->id, 'last_message_at' => now()->subDay(), 'extracted' => ['phone' => null, 'city' => null, 'address' => null, 'items' => [
            ['productId' => $wanted->product_id, 'name' => 'Wanted', 'size' => 'M', 'color' => null, 'quantity' => 1],
        ]]]);
        ChatConversation::factory()->create(['shop_id' => $shop->id, 'last_message_at' => now()->subDays(2), 'messages' => [
            ['author' => 'Buyer', 'fromShop' => false, 'text' => 'this?', 'time' => null, 'productIds' => [$wanted->product_id]],
        ]]);
    });
    soldOn($shop, $wanted, '2026-11-29');
    soldOn($shop, $popular, '2026-11-29');
    soldOn($shop, $popular, '2026-11-30');

    $this->actingAs($owner)->get('/products/analytics')->assertInertia(fn (Assert $page) => $page
        ->has('products.interest', 1)
        ->where('products.interest.0.name', 'Wanted')
        ->where('products.interest.0.views', 9)
        ->where('products.interest.0.chats', 2)
        ->where('products.interest.0.orders', 1)
        ->where('products.hasWebsiteViews', true));
});

it('counts a product page view from the shop website once per call, only for its own active products', function () {
    [, $shop] = ownerWithShop();
    $website = inShop($shop, fn () => ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'subdomain' => 'nino']));
    $product = catalogItem($shop)->product_id;
    $hidden = catalogItem($shop, ['is_active' => false])->product_id;
    $otherShop = catalogItem(ownerWithShop()[1])->product_id;

    $send = fn (mixed $body) => $this->call('POST', "/storefront/{$website->subdomain}/views", [], [], [], ['CONTENT_TYPE' => 'text/plain'], is_string($body) ? $body : json_encode($body));

    $send(['product' => $product])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
    $send(['product' => $product]);
    $send(['product' => $hidden]);
    $send(['product' => $otherShop]);
    $send('not json')->assertNoContent();

    expect(DB::table('product_views')->get(['product_id', 'viewed_on', 'views'])->map(fn ($row) => (array) $row)->all())
        ->toBe([['product_id' => $product, 'viewed_on' => '2026-12-03', 'views' => 2]]);
});
