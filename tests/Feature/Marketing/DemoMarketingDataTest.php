<?php

use App\Models\AdAccount;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Order;
use App\Models\Post;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Shop;
use App\Models\ShopifyStore;
use App\Services\Ads\MarketingFacts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Carbon::setTestNow('2026-12-06 14:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A shop with ten products (the first five with photos), each with sizes, and a Shopify store.
 *
 * @return array{0: Shop, 1: array<int, int>}
 */
function shopForDemoMarketing(): array
{
    [, $shop] = ownerWithShop();

    inShop($shop, function () use ($shop) {
        foreach (range(1, 10) as $index) {
            Product::factory()->withVariants(['S', 'M'], 7)->create(['shop_id' => $shop->id, 'image_path' => $index <= 5 ? "products/{$index}.jpg" : null, 'sell_price' => 8000, 'cost_price' => 3000]);
        }
    });

    // The store comes last: making the products must not push them anywhere.
    ShopifyStore::factory()->create(['shop_id' => $shop->id]);

    return [$shop, inShop($shop, fn () => ProductVariant::query()->pluck('stock_qty', 'id')->all())];
}

it('makes 60 days of orders, chats, sales, posts and ad spend for the advisor, without touching stock', function () {
    Queue::fake();
    Http::fake();
    [$shop, $stock] = shopForDemoMarketing();

    $this->artisan('demo:marketing', ['shop' => $shop->id])->assertSuccessful();

    inShop($shop, function () use ($stock) {
        $orders = Order::query()->where('source_message_id', 'like', 'demo-marketing:%')->get();
        $recent = $orders->filter(fn (Order $order) => $order->created_at->gte(now()->subDays(30)))->count();

        expect($orders->count())->toBeBetween(120, 170)
            ->and($recent)->toBeGreaterThan($orders->count() - $recent)
            ->and($orders->pluck('number')->unique())->toHaveCount($orders->count())
            ->and($orders->max('created_at')->lte(now()))->toBeTrue()
            ->and($orders->min('created_at')->gte(now()->subDays(60)))->toBeTrue()
            ->and($orders->pluck('channel')->map->value->unique()->all())->toContain('instagram', 'facebook', 'whatsapp', 'shopify');

        $chats = ChatConversation::query()->where('external_thread_id', 'like', 'demo-marketing:%')->get();

        expect($chats->count())->toBe(110)
            ->and($chats->whereNotNull('ad_external_id')->count())->toBeGreaterThan(10)
            ->and(Order::query()->whereNotNull('chat_conversation_id')->where('source_message_id', 'like', 'demo-marketing:%')->count())->toBeBetween(30, 60);

        expect(Promotion::query()->orderBy('id')->pluck('name')->all())->toBe(['შავი პარასკევი', 'ზამთრის ფასდაკლება', 'უფასო მიწოდება 100₾-დან'])
            ->and(Post::query()->where('status', Post::PUBLISHED)->count())->toBe(12)
            ->and(Expense::query()->where('category', 'ads')->count())->toBe(3)
            ->and(AdAccount::query()->sole()->is_demo)->toBeTrue()
            ->and(Customer::query()->where('notes', '[demo-marketing]')->count())->toBeGreaterThan(30)
            // Stock is the shop's own business (and may be synced with Shopify): the demo never changes it.
            ->and(ProductVariant::query()->pluck('stock_qty', 'id')->all())->toBe($stock);
    });

    // No advice job and nothing sent to Shopify or Meta.
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('makes history in which the sales and posts tell a story the advisor can read', function () {
    [$shop] = shopForDemoMarketing();

    $this->artisan('demo:marketing', ['shop' => $shop->id])->assertSuccessful();

    $facts = inShop($shop, fn () => app(MarketingFacts::class)->build($shop, CarbonImmutable::now()));
    $sales = collect($facts['promotions'])->keyBy('name');

    expect($facts['sales']['current']['orders'])->toBeGreaterThan($facts['sales']['previous']['orders'])
        ->and($facts['ads'])->not->toBeNull()
        ->and($facts['marketingSpend']['adsExpenses'])->toBe(350.0)
        ->and($facts['chats']['fromAds']['chats'])->toBeGreaterThan(0)
        ->and($facts['posts'])->toHaveCount(12)
        ->and(collect($facts['posts'])->every(fn (array $post) => $post['metrics'] !== null))->toBeTrue()
        ->and(collect($facts['posts'])->pluck('format')->unique()->sort()->values()->all())->toBe(['carousel', 'photo', 'video'])
        ->and($sales['შავი პარასკევი']['during']['orders'])->toBeGreaterThan($sales['შავი პარასკევი']['before']['orders'] + 5)
        ->and($sales['ზამთრის ფასდაკლება']['during']['orders'])->toBeLessThanOrEqual($sales['ზამთრის ფასდაკლება']['before']['orders'] + 3)
        ->and($sales['უფასო მიწოდება 100₾-დან']['state'])->toBe('running');
});

it('removes only its own data with --fresh, and can run again and again', function () {
    [$shop, $stock] = shopForDemoMarketing();
    $own = inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id, 'note' => 'mine']));

    $this->artisan('demo:marketing', ['shop' => $shop->id])->assertSuccessful();
    // Again without --fresh would double the data: refused.
    $this->artisan('demo:marketing', ['shop' => $shop->id])->assertFailed();

    $first = inShop($shop, fn () => Order::query()->count());
    $this->artisan('demo:marketing', ['shop' => $shop->id, '--fresh' => true])->assertSuccessful();
    $this->artisan('demo:marketing', ['shop' => $shop->id, '--fresh' => true])->assertSuccessful();

    inShop($shop, function () use ($first, $own, $stock) {
        expect(Order::query()->count())->toBeBetween(100, 200)
            ->and(Order::query()->count())->toBe($first)
            ->and(Order::query()->whereKey($own->id)->exists())->toBeTrue()
            ->and(ChatConversation::query()->count())->toBe(110)
            ->and(Promotion::query()->count())->toBe(3)
            ->and(Post::query()->count())->toBe(12)
            ->and(Expense::query()->count())->toBe(3)
            ->and(AdAccount::query()->count())->toBe(1)
            ->and(ProductVariant::query()->pluck('stock_qty', 'id')->all())->toBe($stock);
    });
});

it('refuses a missing shop and a shop with too few products', function () {
    [, $shop] = ownerWithShop();

    $this->artisan('demo:marketing', ['shop' => 999999])->assertFailed();
    $this->artisan('demo:marketing', ['shop' => $shop->id])->assertFailed();
});
