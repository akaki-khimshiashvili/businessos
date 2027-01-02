<?php

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\PaymentType;
use App\Events\OrderUpdated;
use App\Jobs\PushShopifyOrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShopifyStore;
use App\Notifications\OrderNotification;
use App\Services\Orders\OrderStatusService;
use App\Services\Shopify\ShopifyApiException;
use App\Services\Shopify\ShopifyOrderImporter;
use App\Services\Shopify\ShopifyOrderPusher;
use App\Services\Shopify\ShopifyPoller;
use App\Services\Shopify\ShopifySync;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
| Orders placed in Shopify: imported as channel "Shopify" (webhook, regular check, first backfill) and their status
| changes sent back (fulfilled, delivered, cancelled).
*/

beforeEach(function () {
    Storage::fake(config('filesystems.default'));
    config(['services.shopify.client_id' => 'sh-client', 'services.shopify.client_secret' => 'sh-secret']);
});

/**
 * A Shopify order as GraphQL returns it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function shopifyOrderNode(array $overrides = []): array
{
    return [
        'id' => 'gid://shopify/Order/5001',
        'name' => '#1001',
        'createdAt' => '2026-12-01T10:00:00Z',
        'updatedAt' => '2026-12-01T10:00:00Z',
        'cancelledAt' => null,
        'displayFinancialStatus' => 'PAID',
        'displayFulfillmentStatus' => 'UNFULFILLED',
        'note' => 'Call before delivery',
        'email' => 'nino@example.com',
        'phone' => null,
        'currentTotalPriceSet' => ['shopMoney' => ['amount' => '56.00']],
        'totalShippingPriceSet' => ['shopMoney' => ['amount' => '6.00']],
        'totalDiscountsSet' => ['shopMoney' => ['amount' => '0.00']],
        'customer' => ['id' => 'gid://shopify/Customer/1', 'firstName' => 'Nino', 'lastName' => 'Beridze', 'email' => 'nino@example.com', 'phone' => '+995 555 12 34 56'],
        'shippingAddress' => ['name' => 'Nino Beridze', 'phone' => null, 'address1' => 'Rustaveli 5', 'address2' => null, 'city' => 'Tbilisi'],
        'lineItems' => ['nodes' => [
            ['id' => 'gid://shopify/LineItem/1', 'title' => 'Black bag', 'variantTitle' => 'M', 'quantity' => 2, 'sku' => null, 'variant' => ['id' => 'gid://shopify/ProductVariant/11'], 'discountedUnitPriceAfterAllDiscountsSet' => ['shopMoney' => ['amount' => '25.00']]],
        ]],
        'fulfillments' => [],
        'paymentGatewayNames' => ['shopify_payments'],
        ...$overrides,
    ];
}

/**
 * A shop with a Shopify store (all permissions) and a linked variant of stock 5 (Shopify variant 11).
 *
 * @return array{0: Shop, 1: ShopifyStore, 2: ProductVariant}
 */
function orderShop(array $storeAttributes = []): array
{
    [, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id, 'location_id' => 'gid://shopify/Location/9', 'polled_at' => now()->subMinutes(10), ...$storeAttributes]);
    $variant = inShop($shop, fn () => ShopifySync::receiving(function () use ($shop): ProductVariant {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'shopify_id' => 'gid://shopify/Product/1', 'name' => 'შავი ჩანთა', 'cost_price' => 1000]);

        return ProductVariant::factory()->create([
            'shop_id' => $shop->id, 'product_id' => $product->id, 'size' => 'M', 'color' => null, 'stock_qty' => 5,
            'shopify_id' => 'gid://shopify/ProductVariant/11', 'shopify_inventory_item_id' => 'gid://shopify/InventoryItem/111',
        ]);
    }));

    return [$shop, $store, $variant];
}

function importShopifyOrder(ShopifyStore $store, array $node): ?Order
{
    return app(ShopifyOrderImporter::class)->importNode($store, $node);
}

/**
 * @return list<array<string, mixed>>
 */
function shopifyRequests(string $needle): array
{
    return Http::recorded(fn ($request): bool => str_contains((string) ($request['query'] ?? ''), $needle))
        ->map(fn (array $pair): array => json_decode((string) json_encode($pair[0]->data()), true))->values()->all();
}

it('brings a Shopify order in as a confirmed Shopify order with its lines, buyer and delivery', function () {
    [$shop, $store, $variant] = orderShop();

    $order = importShopifyOrder($store, shopifyOrderNode());

    inShop($shop, function () use ($order, $variant) {
        $order->load('items', 'customer');

        expect($order)
            ->channel->toBe(OrderChannel::Shopify)
            ->status->toBe(OrderStatus::Confirmed)
            ->shopify_id->toBe('gid://shopify/Order/5001')
            ->shopify_name->toBe('#1001')
            ->payment_type->toBe(PaymentType::PrepaidLink)
            ->delivery_fee->toBe(600)
            ->subtotal->toBe(5000)
            ->total->toBe(5600)
            ->city->toBe('Tbilisi')
            ->delivery_address->toBe('Rustaveli 5')
            ->note->toBe('Call before delivery');
        expect($order->customer->name)->toBe('Nino Beridze')->and($order->customer->phone)->toBe('+995555123456');

        $item = $order->items->sole();
        expect($item->variant_id)->toBe($variant->id)->and($item->qty)->toBe(2)->and($item->unit_price)->toBe(2500)->and($item->unit_cost)->toBe(1000)->and($item->product_name)->toBe('შავი ჩანთა');
        expect($variant->fresh()->stock_qty)->toBe(5);
    });
});

it('is idempotent: importing the same order again changes nothing but what Shopify changed', function () {
    [$shop, $store] = orderShop();

    importShopifyOrder($store, shopifyOrderNode());
    importShopifyOrder($store, shopifyOrderNode(['note' => 'Leave with the neighbour']));

    inShop($shop, function () {
        expect(Order::query()->count())->toBe(1)->and(Customer::query()->count())->toBe(1);
        $order = Order::query()->with('items')->sole();
        expect($order->note)->toBe('Leave with the neighbour')->and($order->items)->toHaveCount(1)->and($order->events()->count())->toBe(1);
    });
});

it('maps Shopify’s state to the order status', function (array $changes, OrderStatus $expected) {
    [$shop, $store] = orderShop();

    $order = importShopifyOrder($store, shopifyOrderNode($changes));

    expect($order->fresh()->status)->toBe($expected);
})->with([
    'unfulfilled' => [[], OrderStatus::Confirmed],
    'fulfilled' => [['displayFulfillmentStatus' => 'FULFILLED', 'fulfillments' => [['displayStatus' => 'IN_TRANSIT', 'status' => 'SUCCESS']]], OrderStatus::Sent],
    'delivered' => [['displayFulfillmentStatus' => 'FULFILLED', 'fulfillments' => [['displayStatus' => 'DELIVERED', 'status' => 'SUCCESS']]], OrderStatus::Delivered],
    'cancelled' => [['cancelledAt' => '2026-12-02T10:00:00Z'], OrderStatus::Cancelled],
]);

it('guesses cash on delivery for an unpaid order paid at the door', function () {
    [, $store] = orderShop();

    $order = importShopifyOrder($store, shopifyOrderNode(['displayFinancialStatus' => 'PENDING', 'paymentGatewayNames' => ['Cash on Delivery (COD)']]));

    expect($order->fresh()->payment_type)->toBe(PaymentType::Cod);
});

it('does not undo the team’s progress when Shopify did not change, and follows Shopify when it did', function () {
    [$shop, $store] = orderShop();
    $order = importShopifyOrder($store, shopifyOrderNode());
    inShop($shop, fn () => Order::query()->whereKey($order->id)->update(['status' => OrderStatus::Packed]));

    importShopifyOrder($store, shopifyOrderNode(['updatedAt' => '2026-12-01T11:00:00Z', 'note' => 'x']));
    expect($order->fresh()->status)->toBe(OrderStatus::Packed);

    importShopifyOrder($store, shopifyOrderNode(['displayFulfillmentStatus' => 'FULFILLED', 'fulfillments' => [['displayStatus' => 'IN_TRANSIT', 'status' => 'SUCCESS']]]));
    expect($order->fresh()->status)->toBe(OrderStatus::Sent)->and($order->fresh()->shopify_synced_status)->toBe('sent');
});

it('matches the buyer to an existing customer by phone and fills only blanks', function () {
    [$shop, $store] = orderShop();
    $customer = inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'ნინო', 'phone' => '+995555123456', 'city' => null]));

    $order = importShopifyOrder($store, shopifyOrderNode());

    expect($order->customer_id)->toBe($customer->id);
    inShop($shop, function () use ($customer) {
        expect(Customer::query()->count())->toBe(1)->and($customer->fresh()->name)->toBe('ნინო')->and($customer->fresh()->city)->toBe('Tbilisi');
    });
});

it('copes with hidden customer data', function () {
    [$shop, $store] = orderShop();

    $order = importShopifyOrder($store, shopifyOrderNode(['customer' => null, 'shippingAddress' => null, 'email' => null]));

    inShop($shop, fn () => expect($order->fresh()->customer->name)->toBe('Shopify customer'));
});

it('does not take or put back local stock for a Shopify order', function () {
    [$shop, $store, $variant] = orderShop();
    Queue::fake();
    $order = importShopifyOrder($store, shopifyOrderNode());
    $statuses = app(OrderStatusService::class);

    inShop($shop, function () use ($statuses, $order, $variant) {
        $statuses->transition($order, OrderStatus::Packed, null);
        expect($variant->fresh()->stock_qty)->toBe(5);

        $statuses->transition($order->fresh(), OrderStatus::Cancelled, null);
        expect($variant->fresh()->stock_qty)->toBe(5)->and($order->fresh()->status)->toBe(OrderStatus::Cancelled);

        $statuses->transition($order->fresh(), OrderStatus::New, null);
        $statuses->transition($order->fresh(), OrderStatus::Confirmed, null);
        expect($variant->fresh()->stock_qty)->toBe(5);
    });
});

it('does not send anything back while orders are being received', function () {
    [, $store] = orderShop();
    Queue::fake();

    importShopifyOrder($store, shopifyOrderNode(['displayFulfillmentStatus' => 'FULFILLED', 'fulfillments' => [['displayStatus' => 'IN_TRANSIT', 'status' => 'SUCCESS']]]));

    Queue::assertNotPushed(PushShopifyOrderStatus::class);
});

it('brings in an order from the orders/create webhook', function () {
    [$shop, $store] = orderShop();
    Http::fake(['*/graphql.json' => Http::response(['data' => ['order' => shopifyOrderNode()]])]);
    $body = json_encode(['id' => 5001, 'admin_graphql_api_id' => 'gid://shopify/Order/5001']);

    $this->call('POST', '/webhooks/shopify', [], [], [], [
        'HTTP_X_SHOPIFY_HMAC_SHA256' => base64_encode(hash_hmac('sha256', $body, 'sh-secret', true)),
        'HTTP_X_SHOPIFY_TOPIC' => 'orders/create',
        'HTTP_X_SHOPIFY_SHOP_DOMAIN' => $store->domain,
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertOk();

    inShop($shop, fn () => expect(Order::query()->sole())->channel->toBe(OrderChannel::Shopify)->shopify_name->toBe('#1001'));
});

it('imports the orders Shopify changed since the last check', function () {
    [$shop, $store] = orderShop();
    Http::fake(['*/graphql.json' => function ($request) {
        $query = (string) ($request['query'] ?? '');

        return Http::response(['data' => str_contains($query, 'orders(first')
            ? ['orders' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => [shopifyOrderNode()]]]
            : []]);
    }]);

    app(ShopifyPoller::class)->poll($store);

    inShop($shop, fn () => expect(Order::query()->sole()->shopify_id)->toBe('gid://shopify/Order/5001'));
    expect(shopifyRequests('orders(first')[0]['variables']['filter'])->toContain('updated_at:>');
});

it('brings in the last 60 days once, after connecting', function () {
    [$shop, $store] = orderShop();
    Http::fake(['*/graphql.json' => Http::response(['data' => ['orders' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => [shopifyOrderNode()]]]])]);

    expect(app(ShopifyOrderImporter::class)->backfill($store))->toBe(1);
    expect(app(ShopifyOrderImporter::class)->backfill($store->fresh()))->toBe(0);

    expect($store->fresh()->orders_imported_at)->not->toBeNull();
    inShop($shop, fn () => expect(Order::query()->count())->toBe(1));
});

it('queues a push when the team moves a Shopify order, but not for other orders or without permission', function () {
    [$shop, $store] = orderShop();
    Queue::fake();
    $order = importShopifyOrder($store, shopifyOrderNode());
    $plain = inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id, 'status' => OrderStatus::Confirmed, 'channel' => OrderChannel::Instagram]));

    inShop($shop, function () use ($order, $plain) {
        app(OrderStatusService::class)->transition($plain, OrderStatus::Cancelled, null);
        Queue::assertNotPushed(PushShopifyOrderStatus::class);

        app(OrderStatusService::class)->transition($order, OrderStatus::Sent, null);
    });

    Queue::assertPushed(PushShopifyOrderStatus::class, fn (PushShopifyOrderStatus $job): bool => $job->orderId === $order->id);
});

it('sends nothing when the store has not approved changing orders', function () {
    [$shop, $store] = orderShop(['scopes' => 'read_products,read_orders']);
    Queue::fake();
    $order = importShopifyOrder($store, shopifyOrderNode());

    inShop($shop, fn () => app(OrderStatusService::class)->transition($order, OrderStatus::Sent, null));

    Queue::assertNotPushed(PushShopifyOrderStatus::class);

    Http::fake();
    app(ShopifyOrderPusher::class)->push($order->id);
    Http::assertNothingSent();
});

it('fulfills the order in Shopify when it goes with the courier', function () {
    [$shop, $store] = orderShop();
    $order = importShopifyOrder($store, shopifyOrderNode());
    Order::withoutGlobalScopes()->whereKey($order->id)->update(['status' => OrderStatus::Sent, 'tracking_number' => 'TR123']);
    Http::fake(['*/graphql.json' => function ($request) {
        $query = (string) ($request['query'] ?? '');

        return Http::response(['data' => match (true) {
            str_contains($query, 'fulfillmentCreate') => ['fulfillmentCreate' => ['fulfillment' => ['id' => 'gid://shopify/Fulfillment/1', 'displayStatus' => 'FULFILLED'], 'userErrors' => []]],
            default => ['order' => ['fulfillmentOrders' => ['nodes' => [['id' => 'gid://shopify/FulfillmentOrder/7', 'status' => 'OPEN'], ['id' => 'gid://shopify/FulfillmentOrder/8', 'status' => 'CLOSED']]], 'fulfillments' => []]],
        }]);
    }]);

    app(ShopifyOrderPusher::class)->push($order->id);

    $sent = shopifyRequests('fulfillmentCreate');
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['variables']['fulfillment'])->toBe([
            'lineItemsByFulfillmentOrder' => [['fulfillmentOrderId' => 'gid://shopify/FulfillmentOrder/7']],
            'notifyCustomer' => false,
            'trackingInfo' => ['number' => 'TR123'],
        ]);
    expect(shopifyRequests('fulfillmentEventCreate'))->toBeEmpty();
    expect($order->fresh()->shopify_synced_status)->toBe('sent');
});

it('adds a delivered event when the order is delivered and the store allows it', function () {
    [, $store] = orderShop();
    $store->forceFill(['scopes' => $store->scopes.',write_fulfillments'])->save();
    $order = importShopifyOrder($store, shopifyOrderNode(['displayFulfillmentStatus' => 'FULFILLED', 'fulfillments' => [['displayStatus' => 'IN_TRANSIT', 'status' => 'SUCCESS']]]));
    Order::withoutGlobalScopes()->whereKey($order->id)->update(['status' => OrderStatus::Delivered]);
    Http::fake(['*/graphql.json' => function ($request) {
        $query = (string) ($request['query'] ?? '');

        return Http::response(['data' => match (true) {
            str_contains($query, 'fulfillmentEventCreate') => ['fulfillmentEventCreate' => ['fulfillmentEvent' => ['id' => 'e1', 'status' => 'DELIVERED'], 'userErrors' => []]],
            default => ['order' => ['fulfillmentOrders' => ['nodes' => [['id' => 'gid://shopify/FulfillmentOrder/7', 'status' => 'CLOSED']]], 'fulfillments' => [['id' => 'gid://shopify/Fulfillment/1', 'displayStatus' => 'IN_TRANSIT']]]],
        }]);
    }]);

    app(ShopifyOrderPusher::class)->push($order->id);

    expect(shopifyRequests('fulfillmentCreate'))->toBeEmpty();
    expect(shopifyRequests('fulfillmentEventCreate')[0]['variables']['event'])->toBe(['fulfillmentId' => 'gid://shopify/Fulfillment/1', 'status' => 'DELIVERED']);
    expect($order->fresh()->shopify_synced_status)->toBe('delivered');
});

it('cancels the order in Shopify and does not bounce the cancellation back', function () {
    [, $store] = orderShop();
    $order = importShopifyOrder($store, shopifyOrderNode());
    Order::withoutGlobalScopes()->whereKey($order->id)->update(['status' => OrderStatus::Cancelled]);
    Http::fake(['*/graphql.json' => Http::response(['data' => ['orderCancel' => ['job' => ['id' => 'j1', 'done' => false], 'orderCancelUserErrors' => []]]])]);

    app(ShopifyOrderPusher::class)->push($order->id);

    $sent = shopifyRequests('orderCancel');
    expect($sent)->toHaveCount(1)->and($sent[0]['variables'])->toBe(['id' => 'gid://shopify/Order/5001']);
    expect($order->fresh()->shopify_synced_status)->toBe('cancelled');

    app(ShopifyOrderPusher::class)->push($order->id);
    expect(shopifyRequests('orderCancel'))->toHaveCount(1);

    importShopifyOrder($store, shopifyOrderNode(['cancelledAt' => '2026-12-02T10:00:00Z']));
    expect($order->fresh()->status)->toBe(OrderStatus::Cancelled);
});

it('reports Shopify’s refusal so the job tries again', function () {
    [, $store] = orderShop();
    $order = importShopifyOrder($store, shopifyOrderNode());
    Order::withoutGlobalScopes()->whereKey($order->id)->update(['status' => OrderStatus::Cancelled]);
    Http::fake(['*/graphql.json' => Http::response(['data' => ['orderCancel' => ['job' => null, 'orderCancelUserErrors' => [['field' => null, 'message' => 'Order cannot be cancelled', 'code' => 'INVALID']]]]])]);

    expect(fn () => app(ShopifyOrderPusher::class)->push($order->id))->toThrow(ShopifyApiException::class);
    expect($order->fresh()->shopify_synced_status)->toBe('confirmed');
});

it('keeps the shipping option chosen at checkout', function () {
    [, $store] = orderShop();

    $order = importShopifyOrder($store, shopifyOrderNode([
        'shippingLine' => ['title' => 'Express (same day)'],
        'fulfillmentOrders' => ['nodes' => [['status' => 'OPEN', 'deliveryMethod' => ['methodType' => 'SHIPPING'], 'assignedLocation' => ['location' => ['fulfillmentService' => null]]]]],
    ]));

    expect($order->fresh())
        ->shipping_method->toBe('Express (same day)')
        ->is_pickup->toBeFalse()
        ->fulfilled_elsewhere->toBeFalse()
        ->delivery_address->toBe('Rustaveli 5');
});

it('marks an order the buyer collects in person, without a delivery address', function () {
    [, $store] = orderShop();

    $order = importShopifyOrder($store, shopifyOrderNode([
        'shippingLine' => ['title' => 'Pickup at Vake store'],
        'shippingAddress' => null,
        'fulfillmentOrders' => ['nodes' => [['status' => 'OPEN', 'deliveryMethod' => ['methodType' => 'PICK_UP'], 'assignedLocation' => ['location' => ['fulfillmentService' => null]]]]],
    ]));

    expect($order->fresh())
        ->is_pickup->toBeTrue()
        ->shipping_method->toBe('Pickup at Vake store')
        ->delivery_address->toBeNull()
        ->city->toBeNull();
});

it('recognises an order an outside fulfillment service ships, by name or because Shopify hides it', function (array $fulfillmentOrders, ?string $service) {
    [, $store] = orderShop();

    $order = importShopifyOrder($store, shopifyOrderNode(['fulfillmentOrders' => ['nodes' => $fulfillmentOrders]]));

    expect($order->fresh())->fulfilled_elsewhere->toBeTrue()->fulfillment_service->toBe($service);
})->with([
    'named' => [[['status' => 'OPEN', 'deliveryMethod' => ['methodType' => 'SHIPPING'], 'assignedLocation' => ['location' => ['fulfillmentService' => ['serviceName' => 'ShipBob', 'type' => 'THIRD_PARTY']]]]], 'ShipBob'],
    'hidden' => [[], null],
]);

it('does not guess an outside service when the store may not read fulfillment orders', function () {
    [, $store] = orderShop(['scopes' => 'read_products,read_orders']);
    Http::fake(['*/graphql.json' => Http::response(['data' => ['order' => shopifyOrderNode()]])]);

    $order = importShopifyOrder($store, app(ShopifyOrderImporter::class)->fetchOrder($store, 'gid://shopify/Order/5001'));

    expect($order->fresh()->fulfilled_elsewhere)->toBeFalse();
    expect(shopifyRequests('order(id')[0]['query'])->not->toContain('fulfillmentOrders');
});

it('asks for fulfillment orders when the store may read them', function () {
    [, $store] = orderShop();
    Http::fake(['*/graphql.json' => Http::response(['data' => ['order' => null]])]);

    app(ShopifyOrderImporter::class)->fetchOrder($store, 'gid://shopify/Order/5001');

    expect(shopifyRequests('order(id')[0]['query'])->toContain('fulfillmentOrders')->toContain('shippingLine');
});

it('leaves fulfilling to the outside service, but still marks the status as sent', function () {
    [, $store] = orderShop();
    $order = importShopifyOrder($store, shopifyOrderNode(['fulfillmentOrders' => ['nodes' => []]]));
    Order::withoutGlobalScopes()->whereKey($order->id)->update(['status' => OrderStatus::Sent]);
    Http::fake();

    app(ShopifyOrderPusher::class)->push($order->id);

    Http::assertNothingSent();
    expect($order->fresh()->shopify_synced_status)->toBe('sent');
});

it('asks for the buyer’s Shopify profile only when reading customers was approved', function () {
    [, $store] = orderShop();
    $importer = app(ShopifyOrderImporter::class);

    expect($importer->fieldsFor($store))->not->toContain('customer {');

    $store->forceFill(['scopes' => $store->scopes.',read_customers'])->save();

    expect($importer->fieldsFor($store->fresh()))->toContain('customer {');
});

it('stops at fulfilled in Shopify when the store may not add delivery events', function () {
    [, $store] = orderShop();
    $order = importShopifyOrder($store, shopifyOrderNode(['displayFulfillmentStatus' => 'FULFILLED', 'fulfillments' => [['displayStatus' => 'FULFILLED', 'status' => 'SUCCESS']]]));
    Order::withoutGlobalScopes()->whereKey($order->id)->update(['status' => OrderStatus::Delivered]);
    Http::fake(['*/graphql.json' => Http::response(['data' => ['order' => ['fulfillmentOrders' => ['nodes' => [['id' => 'gid://shopify/FulfillmentOrder/7', 'status' => 'CLOSED']]], 'fulfillments' => [['id' => 'gid://shopify/Fulfillment/1', 'displayStatus' => 'FULFILLED']]]]])]);

    app(ShopifyOrderPusher::class)->push($order->id);

    expect(shopifyRequests('fulfillmentEventCreate'))->toBeEmpty();
    expect($order->fresh()->shopify_synced_status)->toBe('delivered');
});

describe('telling the team', function () {
    beforeEach(fn () => Notification::fake());

    it('alerts the people who handle orders about a new order, once', function () {
        [$shop, $store] = orderShop(['orders_imported_at' => now()->subDay()]);
        $owner = $shop->recipients()->sole();
        $staff = staffOf($shop);
        $withoutOrders = staffOf($shop);
        $withoutOrders->memberships()->where('shop_id', $shop->id)->sole()->update(['permissions' => ['orders' => false]]);

        $node = shopifyOrderNode(['createdAt' => now()->toIso8601String()]);
        $order = importShopifyOrder($store, $node);
        importShopifyOrder($store, [...$node, 'note' => 'Changed']);

        Notification::assertSentToTimes($owner, OrderNotification::class, 1);
        Notification::assertSentToTimes($staff, OrderNotification::class, 1);
        Notification::assertNotSentTo($withoutOrders, OrderNotification::class);
        Notification::assertSentTo($owner, OrderNotification::class, fn (OrderNotification $notification): bool => $notification->toArray($owner)['orderId'] === $order->id
            && $notification->toArray($owner)['number'] === '#1001'
            && $notification->toArray($owner)['total'] === 5600);
    });

    it('stays quiet about history, old and cancelled orders', function (?string $importedAt, string $placedAt, array $overrides) {
        [, $store] = orderShop(['orders_imported_at' => $importedAt === null ? null : now()->modify($importedAt)]);

        importShopifyOrder($store, shopifyOrderNode(['createdAt' => now()->modify($placedAt)->toIso8601String(), ...$overrides]));

        Notification::assertNothingSent();
    })->with([
        'the first import' => [null, '-1 hour', []],
        'placed before the store was connected' => ['-1 hour', '-2 hours', []],
        'found after a long break' => ['-30 days', '-3 days', []],
        'already cancelled' => ['-1 day', '-1 hour', ['cancelledAt' => '2026-12-01T10:00:00Z']],
    ]);
});

it('refreshes open pages when an order comes in or its status changes, not for a note', function () {
    Event::fake([OrderUpdated::class]);
    [$shop, $store] = orderShop();

    $order = importShopifyOrder($store, shopifyOrderNode());
    Event::assertDispatchedTimes(OrderUpdated::class, 1);

    inShop($shop, fn () => $order->fresh()->update(['note' => 'Ring twice']));
    Event::assertDispatchedTimes(OrderUpdated::class, 1);

    inShop($shop, fn () => $order->fresh()->forceFill(['status' => OrderStatus::Packed])->save());
    Event::assertDispatchedTimes(OrderUpdated::class, 2);
    Event::assertDispatched(OrderUpdated::class, fn (OrderUpdated $event): bool => $event->shopId === $shop->id && $event->orderId === $order->id);
});
