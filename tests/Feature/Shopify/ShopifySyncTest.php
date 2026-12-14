<?php

use App\Enums\OrderStatus;
use App\Jobs\ArchiveShopifyProduct;
use App\Jobs\PollShopifyStore;
use App\Jobs\PushShopifyProduct;
use App\Jobs\PushShopifyStock;
use App\Jobs\SyncShopifyNow;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShopifyStore;
use App\Services\Orders\OrderStatusService;
use App\Services\Shopify\ShopifyPoller;
use App\Services\Shopify\ShopifyProductImporter;
use App\Services\Shopify\ShopifyProductPusher;
use App\Services\Shopify\ShopifyStockPusher;
use App\Services\Shopify\ShopifySync;
use App\Support\Tenancy\CurrentShop;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
| Two-way product and stock sync with Shopify.
*/

beforeEach(function () {
    Storage::fake(config('filesystems.default'));
    config(['services.shopify.client_id' => 'sh-client', 'services.shopify.client_secret' => 'sh-secret']);
});

/**
 * Answers Shopify's GraphQL by a piece of the query; each answer is the "data" part (or a closure returning it).
 *
 * @param  array<string, mixed>  $answers
 */
function syncFake(array $answers): void
{
    Http::fake(['*/graphql.json' => function ($request) use ($answers) {
        $query = (string) ($request['query'] ?? '');

        foreach ($answers as $needle => $data) {
            if (str_contains($query, (string) $needle)) {
                $data = value($data, $request);

                return $data instanceof Response || $data instanceof PromiseInterface ? $data : Http::response(['data' => $data]);
            }
        }

        return Http::response(['data' => []]);
    }]);
}

/**
 * @return list<array<string, mixed>>
 */
function sentQueries(string $needle): array
{
    return Http::recorded(fn ($request): bool => str_contains((string) ($request['query'] ?? ''), $needle))
        ->map(fn (array $pair): array => json_decode((string) json_encode($pair[0]->data()), true))->values()->all();
}

/**
 * A store with a stock location and a product linked to Shopify with one variant (size M, stock 5).
 *
 * @return array{0: Shop, 1: ShopifyStore, 2: Product, 3: ProductVariant}
 */
function linkedVariant(int $stock = 5, array $storeAttributes = []): array
{
    [, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id, 'location_id' => 'gid://shopify/Location/9', 'polled_at' => now()->subMinutes(10), ...$storeAttributes]);

    [$product, $variant] = inShop($shop, fn () => ShopifySync::receiving(function () use ($shop, $stock): array {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'shopify_id' => 'gid://shopify/Product/1']);
        $variant = ProductVariant::factory()->create([
            'shop_id' => $shop->id, 'product_id' => $product->id, 'size' => 'M', 'color' => null, 'stock_qty' => $stock,
            'shopify_id' => 'gid://shopify/ProductVariant/11', 'shopify_inventory_item_id' => 'gid://shopify/InventoryItem/111',
        ]);

        return [$product, $variant];
    }));

    return [$shop, $store, $product, $variant];
}

/**
 * @return array<string, mixed>
 */
function syncNode(string $id, string $title, string $variantId, int $stock, bool $tracked = true): array
{
    return [
        'id' => "gid://shopify/Product/{$id}", 'title' => $title, 'descriptionHtml' => '', 'productType' => '', 'status' => 'ACTIVE',
        'options' => [['name' => 'Size', 'position' => 1]], 'media' => ['nodes' => []],
        'variants' => ['nodes' => [[
            'id' => "gid://shopify/ProductVariant/{$variantId}", 'sku' => 'S-'.$id, 'price' => '10.00', 'inventoryQuantity' => $stock,
            'selectedOptions' => [['name' => 'Size', 'value' => 'M']],
            'inventoryItem' => ['id' => "gid://shopify/InventoryItem/{$variantId}1", 'tracked' => $tracked, 'unitCost' => null],
        ]]],
    ];
}

function syncWebhook(string $topic, ShopifyStore $store, array $payload): TestResponse
{
    $body = json_encode($payload);

    return test()->call('POST', '/webhooks/shopify', [], [], [], [
        'HTTP_X_SHOPIFY_HMAC_SHA256' => base64_encode(hash_hmac('sha256', $body, 'sh-secret', true)),
        'HTTP_X_SHOPIFY_TOPIC' => $topic,
        'HTTP_X_SHOPIFY_SHOP_DOMAIN' => $store->domain,
        'CONTENT_TYPE' => 'application/json',
    ], $body);
}

function stockOf(Shop $shop, int $variantId): ProductVariant
{
    return inShop($shop, fn () => ProductVariant::query()->findOrFail($variantId));
}

it('does not send anything back while data from Shopify is being written', function () {
    Queue::fake();
    [$shop, $store, , $variant] = linkedVariant();
    syncFake(['locations(' => [], 'productsCount' => ['productsCount' => ['count' => 1]], 'products(' => ['products' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => [syncNode('1', 'Tee', '11', 2)]]]]);

    inShop($shop, fn () => ShopifySync::receiving(fn () => $variant->update(['stock_qty' => 1])));
    app(ShopifyProductImporter::class)->run($store);

    Queue::assertNotPushed(PushShopifyStock::class);
    Queue::assertNotPushed(PushShopifyProduct::class);
    expect(stockOf($shop, $variant->id))->stock_qty->toBe(2)->shopify_pending_delta->toBe(0)
        ->and(ShopifySync::isReceiving())->toBeFalse();
});

it('keeps what was sold here and not sent yet when Shopify reports stock', function () {
    [$shop, $store, , $variant] = linkedVariant(stock: 8);
    DB::table('product_variants')->where('id', $variant->id)->update(['shopify_pending_delta' => -2]);
    syncFake(['locations(' => [], 'productsCount' => ['productsCount' => ['count' => 1]], 'products(' => ['products' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => [syncNode('1', 'Tee', '11', 10)]]]]);

    app(ShopifyProductImporter::class)->run($store);

    expect(stockOf($shop, $variant->id)->stock_qty)->toBe(8);
});

it('does not overwrite local stock for stock Shopify does not track', function () {
    [$shop, $store, , $variant] = linkedVariant(stock: 5);
    syncFake(['locations(' => [], 'productsCount' => ['productsCount' => ['count' => 1]], 'products(' => ['products' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => [syncNode('1', 'Tee', '11', 0, tracked: false)]]]]);

    app(ShopifyProductImporter::class)->run($store);

    expect(stockOf($shop, $variant->id))->stock_qty->toBe(5)->shopify_inventory_item_id->toBe('gid://shopify/InventoryItem/111');
});

it('queues a stock change made here as a waiting delta', function () {
    Queue::fake();
    [$shop, , , $variant] = linkedVariant(stock: 5);

    inShop($shop, fn () => $variant->update(['stock_qty' => 3]));

    expect(stockOf($shop, $variant->id)->shopify_pending_delta)->toBe(-2);
    Queue::assertPushed(PushShopifyStock::class, fn (PushShopifyStock $job): bool => $job->variantId === $variant->id);
});

it('queues the stock a confirmed order takes', function () {
    Queue::fake();
    [$owner, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id, 'location_id' => 'gid://shopify/Location/9']);

    $variant = inShop($shop, function () use ($shop, $owner): ProductVariant {
        $product = Product::factory()->create(['shop_id' => $shop->id]);
        $variant = ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'stock_qty' => 5, 'shopify_id' => 'gid://shopify/ProductVariant/11', 'shopify_inventory_item_id' => 'gid://shopify/InventoryItem/111']);
        $customer = Customer::factory()->create(['shop_id' => $shop->id]);
        $order = Order::factory()->create(['shop_id' => $shop->id, 'customer_id' => $customer->id]);
        OrderItem::factory()->create(['order_id' => $order->id, 'shop_id' => $shop->id, 'variant_id' => $variant->id, 'qty' => 2, 'unit_price' => 4500]);
        app(OrderStatusService::class)->transition($order, OrderStatus::Confirmed, $owner);

        return $variant;
    });

    expect(stockOf($shop, $variant->id))->stock_qty->toBe(3)->shopify_pending_delta->toBe(-2);
    Queue::assertPushed(PushShopifyStock::class, 1);
    expect($store->exists)->toBeTrue();
});

it('sends the waiting change as a delta with the location and inventory item, then clears it', function () {
    [$shop, , , $variant] = linkedVariant();
    DB::table('product_variants')->where('id', $variant->id)->update(['shopify_pending_delta' => -2]);
    syncFake(['inventoryAdjustQuantities' => ['inventoryAdjustQuantities' => ['userErrors' => []]]]);

    (new PushShopifyStock($variant->id))->handle(app(ShopifyStockPusher::class));

    $sent = sentQueries('inventoryAdjustQuantities');
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['variables']['input']['name'])->toBe('available')
        ->and($sent[0]['variables']['input']['changes'][0])->toMatchArray(['inventoryItemId' => 'gid://shopify/InventoryItem/111', 'locationId' => 'gid://shopify/Location/9', 'delta' => -2])
        ->and($sent[0]['variables']['key'])->not->toBe('')
        ->and(stockOf($shop, $variant->id)->shopify_pending_delta)->toBe(0);
});

it('changes stock at a location where the item is stocked, not at an empty one', function () {
    [, , , $variant] = linkedVariant();
    DB::table('product_variants')->where('id', $variant->id)->update(['shopify_pending_delta' => -1]);
    syncFake([
        'inventoryLevels' => ['inventoryItem' => ['inventoryLevels' => ['nodes' => [['location' => ['id' => 'gid://shopify/Location/7']]]]]],
        'inventoryAdjustQuantities' => ['inventoryAdjustQuantities' => ['userErrors' => []]],
    ]);

    (new PushShopifyStock($variant->id))->handle(app(ShopifyStockPusher::class));

    expect(sentQueries('inventoryAdjustQuantities')[0]['variables']['input']['changes'][0]['locationId'])->toBe('gid://shopify/Location/7');
});

it('puts the change back when Shopify refuses it', function () {
    [$shop, , , $variant] = linkedVariant();
    DB::table('product_variants')->where('id', $variant->id)->update(['shopify_pending_delta' => -2]);
    Http::fake(['*/graphql.json' => Http::response([], 500)]);

    expect(fn () => (new PushShopifyStock($variant->id))->handle(app(ShopifyStockPusher::class)))->toThrow(Exception::class);

    expect(stockOf($shop, $variant->id)->shopify_pending_delta)->toBe(-2);
});

it('sends two quick changes as one adjustment', function () {
    Queue::fake();
    [$shop, , , $variant] = linkedVariant(stock: 5);

    inShop($shop, function () use ($variant): void {
        $variant->update(['stock_qty' => 4]);
        $variant->update(['stock_qty' => 3]);
    });

    Queue::assertPushed(PushShopifyStock::class, 1);
    syncFake(['inventoryAdjustQuantities' => ['inventoryAdjustQuantities' => ['userErrors' => []]]]);
    (new PushShopifyStock($variant->id))->handle(app(ShopifyStockPusher::class));

    $sent = sentQueries('inventoryAdjustQuantities');
    expect($sent)->toHaveCount(1)->and($sent[0]['variables']['input']['changes'][0]['delta'])->toBe(-2);
});

it('imports a product when Shopify says it changed', function () {
    [$shop, $store] = linkedVariant();
    syncFake(['product(id' => ['product' => syncNode('5', 'Fresh hat', '51', 4)]]);

    syncWebhook('products/update', $store, ['id' => 5, 'admin_graphql_api_id' => 'gid://shopify/Product/5'])->assertOk();

    $product = inShop($shop, fn () => Product::query()->where('shopify_id', 'gid://shopify/Product/5')->with('variants')->first());
    expect($product)->not->toBeNull()->and($product->variants[0]->stock_qty)->toBe(4);
    expect(sentQueries('inventoryAdjustQuantities'))->toBe([]);
});

it('sets stock from a Shopify stock webhook without sending anything back', function () {
    [$shop, $store, , $variant] = linkedVariant(stock: 5);
    syncFake(['inventoryItem(id' => ['inventoryItem' => ['id' => 'gid://shopify/InventoryItem/111', 'tracked' => true, 'variant' => ['id' => 'gid://shopify/ProductVariant/11', 'inventoryQuantity' => 2, 'product' => ['id' => 'gid://shopify/Product/1']]]]]);

    syncWebhook('inventory_levels/update', $store, ['inventory_item_id' => 111, 'location_id' => 9, 'available' => 2])->assertOk();

    expect(stockOf($shop, $variant->id))->stock_qty->toBe(2)->shopify_pending_delta->toBe(0);
    expect(sentQueries('inventoryAdjustQuantities'))->toBe([]);
});

it('hides, but keeps, a product deleted in Shopify', function () {
    [$shop, $store, $product, $variant] = linkedVariant();

    syncWebhook('products/delete', $store, ['id' => 1])->assertOk();

    $kept = inShop($shop, fn () => Product::query()->findOrFail($product->id));
    expect($kept)->is_active->toBeFalse()->shopify_id->toBeNull()
        ->and(stockOf($shop, $variant->id)->shopify_id)->toBeNull();
});

it('only marks the time on the first check', function () {
    [, $store] = linkedVariant(storeAttributes: ['polled_at' => null]);
    Http::fake();

    app(ShopifyPoller::class)->poll($store);

    expect($store->refresh()->polled_at)->not->toBeNull()->and(sentQueries('products('))->toBe([]);
});

it('imports changed products and updates stock and vanished products in the poll', function () {
    [$shop, $store, $product, $variant] = linkedVariant(stock: 5);
    $vanished = inShop($shop, fn () => ShopifySync::receiving(function () use ($shop): Product {
        $other = Product::factory()->create(['shop_id' => $shop->id, 'shopify_id' => 'gid://shopify/Product/2']);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $other->id, 'shopify_id' => 'gid://shopify/ProductVariant/21', 'stock_qty' => 3]);

        return $other;
    }));
    syncFake([
        'products(first: 50' => ['products' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => [syncNode('7', 'Brand new', '71', 1)]]],
        'productVariants(' => ['productVariants' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => [
            ['id' => 'gid://shopify/ProductVariant/11', 'inventoryQuantity' => 7, 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/111', 'tracked' => true], 'product' => ['id' => 'gid://shopify/Product/1']],
            ['id' => 'gid://shopify/ProductVariant/71', 'inventoryQuantity' => 1, 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/711', 'tracked' => true], 'product' => ['id' => 'gid://shopify/Product/7']],
        ]]],
    ]);

    app(ShopifyPoller::class)->poll($store);

    expect(stockOf($shop, $variant->id)->stock_qty)->toBe(7);
    inShop($shop, function () use ($vanished): void {
        expect(Product::query()->where('shopify_id', 'gid://shopify/Product/7')->exists())->toBeTrue()
            ->and(Product::query()->findOrFail($vanished->id))->is_active->toBeFalse()->shopify_id->toBeNull();
    });
    expect(sentQueries('products(first: 50')[0]['variables']['filter'])->toStartWith("updated_at:>'")
        ->and($store->refresh()->stock_checked_at)->not->toBeNull();
});

it('does not hide products when the stock check could not read every page', function () {
    [$shop, $store, $product] = linkedVariant();
    syncFake([
        'products(first: 50' => ['products' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => []]],
        'productVariants(' => fn () => Http::response([], 500),
    ]);

    app(ShopifyPoller::class)->poll($store);

    expect(inShop($shop, fn () => Product::query()->findOrFail($product->id))->is_active)->toBeTrue()
        ->and($store->refresh()->stock_checked_at)->toBeNull();
});

it('queues one check per active store', function () {
    Queue::fake();
    linkedVariant();
    ShopifyStore::factory()->create(['status' => 'error']);

    $this->artisan('shopify:poll')->assertSuccessful();

    Queue::assertPushed(PollShopifyStore::class, 1);
});

it('sends a new local product to Shopify with its options, price and stock, and keeps the ids', function () {
    Queue::fake();
    [, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id, 'location_id' => 'gid://shopify/Location/9']);
    $product = inShop($shop, function () use ($shop): Product {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'კაბა', 'name_en' => 'Dress', 'sell_price' => 1250, 'cost_price' => 500, 'sku' => 'D-1', 'description' => "Soft\nlinen"]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'size' => 'S', 'color' => 'Blue', 'stock_qty' => 3]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'size' => 'M', 'color' => 'Blue', 'stock_qty' => 4]);

        return $product;
    });
    Queue::assertPushed(PushShopifyProduct::class);
    syncFake(['productSet' => ['productSet' => ['userErrors' => [], 'product' => ['id' => 'gid://shopify/Product/55', 'variants' => ['nodes' => [
        ['id' => 'gid://shopify/ProductVariant/1', 'selectedOptions' => [['name' => 'Size', 'value' => 'S'], ['name' => 'Color', 'value' => 'Blue']], 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/1']],
        ['id' => 'gid://shopify/ProductVariant/2', 'selectedOptions' => [['name' => 'Size', 'value' => 'M'], ['name' => 'Color', 'value' => 'Blue']], 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/2']],
    ]]]]]]);

    (new PushShopifyProduct($product->id))->handle(app(ShopifyProductPusher::class));

    $input = sentQueries('productSet')[0]['variables']['input'];
    expect($input)->toMatchArray(['title' => 'Dress', 'status' => 'ACTIVE', 'descriptionHtml' => 'Soft<br>linen'])
        ->and(array_column($input['productOptions'], 'name'))->toBe(['Size', 'Color'])
        ->and($input['variants'][0])->toMatchArray(['price' => '12.50', 'sku' => 'D-1'])
        ->and($input['variants'][1]['inventoryQuantities'][0])->toBe(['locationId' => 'gid://shopify/Location/9', 'name' => 'available', 'quantity' => 4])
        ->and($input['variants'][0]['inventoryItem'])->toBe(['tracked' => true, 'cost' => '5.00']);

    inShop($shop, function () use ($product): void {
        expect(Product::query()->findOrFail($product->id)->shopify_id)->toBe('gid://shopify/Product/55')
            ->and(ProductVariant::query()->where('product_id', $product->id)->orderBy('id')->pluck('shopify_inventory_item_id')->all())->toBe(['gid://shopify/InventoryItem/1', 'gid://shopify/InventoryItem/2']);
    });
    expect($store->exists)->toBeTrue();
});

it('does not queue new products when sending them is switched off or the product is hidden', function () {
    Queue::fake();
    [, $shop] = ownerWithShop();
    ShopifyStore::factory()->create(['shop_id' => $shop->id, 'push_new_products' => false]);

    inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id]));

    Queue::assertNotPushed(PushShopifyProduct::class);
});

it('updates a linked product and its variants when it is edited here', function () {
    Queue::fake();
    [$shop, , $product] = linkedVariant();

    inShop($shop, fn () => $product->update(['name_en' => 'New title', 'sell_price' => 1500]));

    Queue::assertPushed(PushShopifyProduct::class);
    syncFake(['product(id' => ['product' => ['id' => 'gid://shopify/Product/1', 'options' => [['name' => 'Size', 'position' => 1]]]]]);
    (new PushShopifyProduct($product->id))->handle(app(ShopifyProductPusher::class));

    expect(sentQueries('productUpdate')[0]['variables']['product'])->toMatchArray(['id' => 'gid://shopify/Product/1', 'title' => 'New title']);
    $bulk = sentQueries('productVariantsBulkUpdate')[0]['variables'];
    expect($bulk['productId'])->toBe('gid://shopify/Product/1')
        ->and($bulk['variants'][0])->toMatchArray(['id' => 'gid://shopify/ProductVariant/11', 'price' => '15.00']);
});

it('hides a product in Shopify when it is deleted here', function () {
    Queue::fake();
    [$shop, $store, $product] = linkedVariant();

    inShop($shop, fn () => $product->delete());

    Queue::assertPushed(ArchiveShopifyProduct::class, fn (ArchiveShopifyProduct $job): bool => $job->productGid === 'gid://shopify/Product/1');
    syncFake(['productUpdate' => ['productUpdate' => ['userErrors' => []]]]);
    (new ArchiveShopifyProduct($store->id, 'gid://shopify/Product/1'))->handle(app(ShopifyProductPusher::class));

    expect(sentQueries('productUpdate')[0]['variables']['product'])->toBe(['id' => 'gid://shopify/Product/1', 'status' => 'DRAFT']);
});

it('sends the products not in Shopify yet, for the owner only', function () {
    Queue::fake();
    [$owner, $shop] = ownerWithShop();
    ShopifyStore::factory()->create(['shop_id' => $shop->id]);
    inShop($shop, function () use ($shop): void {
        Product::factory()->count(2)->create(['shop_id' => $shop->id]);
        Product::factory()->create(['shop_id' => $shop->id, 'shopify_id' => 'gid://shopify/Product/9']);
        Product::factory()->inactive()->create(['shop_id' => $shop->id]);
    });
    Queue::fake();

    $this->actingAs(staffOf($shop))->post('/settings/channels/shopify/push-all')->assertForbidden();
    $this->actingAs($owner)->post('/settings/channels/shopify/push-all')->assertRedirect();

    Queue::assertPushed(PushShopifyProduct::class, 2);
});

it('lets only the owner start a manual sync, which sends waiting stock before reading Shopify', function () {
    Queue::fake();
    [$owner, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id, 'location_id' => 'gid://shopify/Location/9']);

    $this->actingAs(staffOf($shop))->post('/products/shopify-sync')->assertForbidden();
    $this->actingAs($owner)->post('/products/shopify-sync')->assertRedirect();

    expect($store->refresh()->status)->toBe('importing');
    Queue::assertPushed(SyncShopifyNow::class, 1);
});

it('sends waiting stock first, then imports and compares stock, in a manual sync', function () {
    [$shop, $store, , $variant] = linkedVariant(stock: 8);
    DB::table('product_variants')->where('id', $variant->id)->update(['shopify_pending_delta' => -2]);
    $order = [];
    Http::fake(['*/graphql.json' => function ($request) use (&$order) {
        $query = (string) $request['query'];
        $order[] = match (true) {
            str_contains($query, 'inventoryAdjustQuantities') => 'adjust',
            str_contains($query, 'productVariants(') => 'sweep',
            str_contains($query, 'products(') => 'import',
            default => 'other',
        };

        return Http::response(['data' => match (true) {
            str_contains($query, 'inventoryAdjustQuantities') => ['inventoryAdjustQuantities' => ['userErrors' => []]],
            str_contains($query, 'productVariants(') => ['productVariants' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => [['id' => 'gid://shopify/ProductVariant/11', 'inventoryQuantity' => 8, 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/111', 'tracked' => true], 'product' => ['id' => 'gid://shopify/Product/1']]]]],
            str_contains($query, 'products(') => ['products' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => [syncNode('1', 'Tee', '11', 8)]]],
            default => [],
        }]);
    }]);

    (new SyncShopifyNow($store->id))->handle(app(ShopifyStockPusher::class), app(ShopifyProductImporter::class), app(ShopifyPoller::class), app(CurrentShop::class));

    expect(array_values(array_filter($order, fn (string $step): bool => $step !== 'other')))->toBe(['adjust', 'import', 'sweep'])
        ->and($store->refresh())->status->toBe('active')->polled_at->not->toBeNull()
        ->and(stockOf($shop, $variant->id)->stock_qty)->toBe(8);
});

it('never unpublishes in Shopify a product hidden only by the plan’s product limit', function () {
    Queue::fake();
    config(['businessos.plans.start.products' => 1]);
    [$shop, $store, $product] = linkedVariant();
    inShop($shop, fn () => ShopifySync::receiving(fn () => $product->update(['is_active' => false])));
    inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id]));
    inShop($shop, fn () => $product->update(['is_active' => true, 'sell_price' => 1700]));

    expect(inShop($shop, fn () => $product->fresh()))->is_active->toBeFalse()->hidden_by_limit->toBeTrue();

    syncFake(['product(id' => ['product' => ['id' => 'gid://shopify/Product/1', 'options' => [['name' => 'Size', 'position' => 1]]]]]);
    (new PushShopifyProduct($product->id))->handle(app(ShopifyProductPusher::class));

    expect(sentQueries('productUpdate')[0]['variables']['product'])
        ->toHaveKey('id', 'gid://shopify/Product/1')
        ->not->toHaveKey('status');
});
