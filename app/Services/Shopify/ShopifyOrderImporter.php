<?php

namespace App\Services\Shopify;

use App\Enums\CustomerStage;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShopifyStore;
use App\Notifications\OrderNotification;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStatusService;
use App\Support\Money;
use App\Support\Redactor;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Brings orders placed in Shopify into Orders (channel "Shopify"), by webhook, by the regular check and as a first
 * backfill of the last 60 days. Importing is idempotent: an order is found by its Shopify id.
 *
 * - Stock is not touched: Shopify already counted it, and the stock sync brings the new counts.
 * - The status follows Shopify only when Shopify's state changed since the last time (shopify_synced_status), so the
 *   team's own progress here (e.g. "Packed") is not undone by an order that did not change in Shopify.
 *
 * Runs with the store's shop as the current shop and with pushing to Shopify suppressed.
 */
class ShopifyOrderImporter
{
    /** How far back the first import goes (Shopify only shares the last 60 days without extra approval). */
    public const BACKFILL_DAYS = 60;

    /** An order older than this is brought in quietly: after a long break nobody needs an alert for each one. */
    private const ANNOUNCE_WITHIN_HOURS = 48;

    /** The fields of an order that the import reads (shared by the webhooks, the check and the backfill). */
    public const ORDER_FIELDS = <<<'GRAPHQL'
        id
        name
        createdAt
        updatedAt
        cancelledAt
        displayFinancialStatus
        displayFulfillmentStatus
        note
        email
        phone
        currentTotalPriceSet { shopMoney { amount } }
        totalShippingPriceSet { shopMoney { amount } }
        totalDiscountsSet { shopMoney { amount } }
        shippingAddress { name phone address1 address2 city }
        lineItems(first: 100) {
            nodes {
                id
                title
                variantTitle
                quantity
                sku
                variant { id }
                discountedUnitPriceAfterAllDiscountsSet { shopMoney { amount } }
            }
        }
        fulfillments(first: 10) { displayStatus status }
        paymentGatewayNames
        shippingLine { title }
        GRAPHQL;

    /** The buyer's Shopify profile: Shopify refuses the whole query for it unless reading customers was approved. */
    public const CUSTOMER_FIELDS = 'customer { id firstName lastName email phone }';

    /**
     * Who ships each part of the order and how it reaches the buyer. Read only when the store approved reading
     * fulfillment orders: without that Shopify refuses the whole query. Orders that an outside service ships are only
     * listed with the third-party permission; without it they are simply missing from the list.
     */
    public const FULFILLMENT_ORDER_FIELDS = <<<'GRAPHQL'
        fulfillmentOrders(first: 10) {
            nodes {
                status
                deliveryMethod { methodType }
                assignedLocation { location { fulfillmentService { serviceName type } } }
            }
        }
        GRAPHQL;

    public function __construct(
        private ShopifyClient $shopify,
        private CurrentShop $currentShop,
        private OrderService $orders,
        private OrderStatusService $statuses,
    ) {}

    /**
     * One order read again from Shopify by its id; null when Shopify no longer has it.
     *
     * @return array<string, mixed>|null
     *
     * @throws ShopifyApiException
     */
    public function fetchOrder(ShopifyStore $store, string $gid): ?array
    {
        $node = $this->shopify->graphql($store, 'query ($id: ID!) { order(id: $id) { '.$this->fieldsFor($store).' } }', ['id' => $gid])['order'] ?? null;

        return is_array($node) ? $node : null;
    }

    /**
     * The order fields this store lets the app read.
     */
    public function fieldsFor(ShopifyStore $store): string
    {
        return implode("\n", array_filter([
            self::ORDER_FIELDS,
            $store->hasScope('read_customers') ? self::CUSTOMER_FIELDS : null,
            $store->canReadFulfillmentOrders() ? self::FULFILLMENT_ORDER_FIELDS : null,
        ]));
    }

    /**
     * How the order reaches the buyer: the shipping option chosen at checkout, whether they collect it in person, and
     * whether an outside fulfillment service (a warehouse app) ships it instead of the team.
     *
     * An order with no fulfillment order the app may see is handled by such a service: Shopify hides those unless the
     * third-party permission was approved, and then it also tells the service's name.
     *
     * @param  array<string, mixed>  $node
     * @return array{shipping_method: string|null, is_pickup: bool, fulfilled_elsewhere: bool, fulfillment_service: string|null}
     */
    public static function deliveryOf(array $node): array
    {
        $title = trim((string) ($node['shippingLine']['title'] ?? ''));
        $fulfillmentOrders = array_values(array_filter((array) ($node['fulfillmentOrders']['nodes'] ?? []), 'is_array'));
        $pickup = false;
        $service = null;

        foreach ($fulfillmentOrders as $fulfillmentOrder) {
            $pickup = $pickup || ($fulfillmentOrder['deliveryMethod']['methodType'] ?? null) === 'PICK_UP';
            $outside = (array) ($fulfillmentOrder['assignedLocation']['location']['fulfillmentService'] ?? []);

            if (($outside['type'] ?? null) === 'THIRD_PARTY' && filled($outside['serviceName'] ?? null)) {
                $service ??= mb_substr(trim((string) $outside['serviceName']), 0, 120);
            }
        }

        $hidden = array_key_exists('fulfillmentOrders', $node) && $fulfillmentOrders === [] && ($node['lineItems']['nodes'] ?? []) !== [];

        return [
            'shipping_method' => $title !== '' ? mb_substr($title, 0, 120) : null,
            'is_pickup' => $pickup,
            'fulfilled_elsewhere' => $service !== null || $hidden,
            'fulfillment_service' => $service,
        ];
    }

    /**
     * Brings in the orders of the last 60 days once after connecting. Does nothing when it was done before or the
     * store has not approved reading orders. Returns how many orders were read.
     *
     * @throws ShopifyApiException
     */
    public function backfill(ShopifyStore $store): int
    {
        if ($store->orders_imported_at !== null || ! $store->canReadOrders()) {
            return 0;
        }

        try {
            $count = $this->importUpdatedSince($store, now()->subDays(self::BACKFILL_DAYS), 'created_at');
        } catch (ShopifyApiException $exception) {
            if ($exception->isUnauthorized()) {
                throw $exception;
            }

            Log::warning('Shopify order backfill failed', ['store' => $store->domain, 'error' => Redactor::scrub($exception->getMessage())]);

            return 0;
        }

        $store->forceFill(['orders_imported_at' => now()])->save();

        return $count;
    }

    /**
     * Imports the orders Shopify changed since the given time (a failing order is logged and skipped).
     *
     * @param  string  $field  The Shopify date to filter on
     * @return int Orders read
     *
     * @throws ShopifyApiException
     */
    public function importUpdatedSince(ShopifyStore $store, Carbon $since, string $field = 'updated_at'): int
    {
        $filter = $field.":>'".$since->copy()->utc()->format('Y-m-d\TH:i:s\Z')."'";
        $query = 'query ($cursor: String, $filter: String) { orders(first: 50, after: $cursor, query: $filter, sortKey: UPDATED_AT) { pageInfo { hasNextPage endCursor } nodes { '.$this->fieldsFor($store).' } } }';
        $cursor = null;
        $read = 0;

        do {
            $page = (array) ($this->shopify->graphql($store, $query, ['cursor' => $cursor, 'filter' => $filter])['orders'] ?? []);

            foreach ((array) ($page['nodes'] ?? []) as $node) {
                $read++;

                try {
                    $this->importNode($store, (array) $node);
                } catch (Throwable $exception) {
                    Log::warning('Shopify order import failed', ['store' => $store->domain, 'order' => $node['id'] ?? null, 'error' => Redactor::scrub($exception->getMessage())]);
                }
            }

            $hasNext = (bool) ($page['pageInfo']['hasNextPage'] ?? false);
            $cursor = $page['pageInfo']['endCursor'] ?? null;
        } while ($hasNext && $cursor !== null);

        return $read;
    }

    /**
     * Creates or updates the order of one Shopify order node.
     *
     * @param  array<string, mixed>  $node
     */
    public function importNode(ShopifyStore $store, array $node): ?Order
    {
        $gid = $node['id'] ?? null;

        if (! is_string($gid) || $gid === '') {
            return null;
        }

        $shop = Shop::query()->findOrFail($store->shop_id);

        return ShopifySync::receiving(fn (): Order => $this->currentShop->runAs($shop, function () use ($store, $shop, $gid, $node): Order {
            $order = $this->import($shop, $gid, $node, $store->currencyMismatch());

            if ($order->wasRecentlyCreated && $this->isNews($store, $order, $node)) {
                Notification::send($shop->recipients(), new OrderNotification($order, $shop));
            }

            return $order;
        }));
    }

    /**
     * Whether the team should hear about it: an order just placed, not one brought in with the shop's history.
     *
     * @param  array<string, mixed>  $node
     */
    private function isNews(ShopifyStore $store, Order $order, array $node): bool
    {
        if (! is_string($node['createdAt'] ?? null) || $order->status === OrderStatus::Cancelled) {
            return false;
        }

        $placedAt = Carbon::parse($node['createdAt']);

        return $store->orders_imported_at !== null
            && $placedAt->gte($store->orders_imported_at)
            && $placedAt->gt(now()->subHours(self::ANNOUNCE_WITHIN_HOURS));
    }

    /**
     * What a Shopify order is here: cancelled, delivered, with the courier, or (the order is already placed) confirmed.
     *
     * @param  array<string, mixed>  $node
     */
    public static function statusOf(array $node): OrderStatus
    {
        if (filled($node['cancelledAt'] ?? null)) {
            return OrderStatus::Cancelled;
        }

        $fulfillments = array_values(array_filter((array) ($node['fulfillments'] ?? []), fn (mixed $fulfillment): bool => is_array($fulfillment) && ($fulfillment['status'] ?? 'SUCCESS') !== 'CANCELLED'));
        $delivered = $fulfillments !== [] && array_reduce($fulfillments, fn (bool $all, array $fulfillment): bool => $all && in_array($fulfillment['displayStatus'] ?? null, ['DELIVERED', 'PICKED_UP'], true), true);
        $fulfillment = $node['displayFulfillmentStatus'] ?? null;

        if ($delivered && $fulfillment === 'FULFILLED') {
            return OrderStatus::Delivered;
        }

        if (in_array($fulfillment, ['FULFILLED', 'PARTIALLY_FULFILLED'], true)) {
            return OrderStatus::Sent;
        }

        return OrderStatus::Confirmed;
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function import(Shop $shop, string $gid, array $node, bool $skipAmounts = false): Order
    {
        $target = self::statusOf($node);

        $order = DB::transaction(function () use ($shop, $gid, $node, $skipAmounts): Order {
            $existing = Order::query()->where('shopify_id', $gid)->lockForUpdate()->first();
            $customer = $this->resolveCustomer($node, $existing?->customer);
            $paid = in_array($node['displayFinancialStatus'] ?? null, ['PAID', 'PARTIALLY_PAID'], true);
            $address = (array) ($node['shippingAddress'] ?? []);
            $lines = $this->lines((array) ($node['lineItems']['nodes'] ?? []), $skipAmounts);
            $subtotal = array_sum(array_map(fn (array $line): int => $line['qty'] * $line['unit_price'], $lines));
            $deliveryFee = $skipAmounts ? 0 : (int) Money::parse((string) ($node['totalShippingPriceSet']['shopMoney']['amount'] ?? '0'));
            $delivery = self::deliveryOf($node);

            $details = [
                ...$delivery,
                'customer_id' => $customer->id,
                'shopify_name' => mb_substr((string) ($node['name'] ?? ''), 0, 40) ?: null,
                // A buyer who collects the order has no delivery address (not even the one saved on their profile).
                'delivery_address' => $delivery['is_pickup'] ? null : ($this->addressText($address) ?? $customer->address),
                'city' => $delivery['is_pickup'] ? null : (filled($address['city'] ?? null) ? mb_substr((string) $address['city'], 0, 80) : $customer->city),
                'note' => filled($node['note'] ?? null) ? (string) $node['note'] : null,
                // The lines are priced after discounts, so the discount is already inside the subtotal.
                'subtotal' => $subtotal,
                'discount' => 0,
                'delivery_fee' => $deliveryFee,
                'total' => $subtotal + $deliveryFee,
            ];

            if ($existing === null) {
                $isCod = ! $paid && $this->isCashOnDelivery((array) ($node['paymentGatewayNames'] ?? []));
                $order = new Order([
                    ...$details,
                    'shop_id' => $shop->id,
                    'number' => $this->orders->nextNumber($shop),
                    'channel' => OrderChannel::Shopify,
                    'status' => OrderStatus::Confirmed,
                    'payment_type' => $paid ? PaymentType::PrepaidLink : ($isCod ? PaymentType::Cod : PaymentType::BankTransfer),
                    'payment_status' => $paid ? PaymentStatus::Paid : PaymentStatus::Unpaid,
                    'shopify_id' => $gid,
                    'shopify_synced_status' => OrderStatus::Confirmed->value,
                ]);
                $order->save();
                $order->events()->create(['type' => 'created', 'payload' => ['channel' => OrderChannel::Shopify->value], 'actor_id' => null]);
                $this->writeItems($order, $lines);

                return $order;
            }

            $existing->fill($details);

            if ($paid && $existing->payment_status === PaymentStatus::Unpaid) {
                $existing->payment_status = $existing->payment_type === PaymentType::Cod ? PaymentStatus::CodReceived : PaymentStatus::Paid;
            }

            $existing->save();
            $existing->items()->delete();
            $this->writeItems($existing, $lines);

            return $existing;
        });

        return $this->followStatus($order, $target);
    }

    /**
     * Moves the order to what Shopify now says, but only if Shopify's state changed since the last time.
     */
    private function followStatus(Order $order, OrderStatus $target): Order
    {
        if ($order->shopify_synced_status === $target->value) {
            return $order;
        }

        $order->forceFill(['shopify_synced_status' => $target->value])->save();

        if ($order->status === $target) {
            return $order;
        }

        // A packed order whose payment was just settled in Shopify stays packed; only real fulfillment or cancellation moves it.
        if ($target === OrderStatus::Confirmed && $order->status !== OrderStatus::Cancelled) {
            return $order;
        }

        // Shopify says "fulfilled" for an order the team already marked delivered (or returned): that is not news.
        if ($target === OrderStatus::Sent && in_array($order->status, [OrderStatus::Delivered, OrderStatus::Returned], true)) {
            return $order;
        }

        try {
            return $this->statuses->transition($order, $target, null, null, 'From Shopify');
        } catch (ValidationException $exception) {
            Log::info('Shopify order status not applied', ['order' => $order->id, 'to' => $target->value, 'error' => collect($exception->errors())->flatten()->first()]);

            return $order;
        }
    }

    /**
     * @param  list<array{variant_id: int|null, product_name: string, variant_label: string|null, qty: int, unit_price: int, unit_cost: int}>  $lines
     */
    private function writeItems(Order $order, array $lines): void
    {
        $order->items()->createMany($lines);
    }

    /**
     * @param  array<int, mixed>  $nodes
     * @param  bool  $skipAmounts  The Shopify store sells in another currency: its amounts are not read; a matched product keeps this shop's own price, anything else 0
     * @return list<array{variant_id: int|null, product_name: string, variant_label: string|null, qty: int, unit_price: int, unit_cost: int}>
     */
    private function lines(array $nodes, bool $skipAmounts = false): array
    {
        $gids = array_values(array_filter(array_map(fn (mixed $line): mixed => is_array($line) ? ($line['variant']['id'] ?? null) : null, $nodes), 'is_string'));
        $variants = $gids === [] ? collect() : ProductVariant::query()->with('product:id,name,cost_price,sell_price')->whereIn('shopify_id', $gids)->get()->keyBy('shopify_id');
        $lines = [];

        foreach ($nodes as $line) {
            if (! is_array($line)) {
                continue;
            }

            $variant = is_string($line['variant']['id'] ?? null) ? $variants->get($line['variant']['id']) : null;
            $label = $variant !== null ? implode(' / ', array_filter([$variant->size, $variant->color])) : trim((string) ($line['variantTitle'] ?? ''));

            $lines[] = [
                'variant_id' => $variant?->id,
                'product_name' => $variant !== null ? $variant->product->name : mb_substr(trim((string) ($line['title'] ?? '')) ?: 'Shopify', 0, 160),
                'variant_label' => $label !== '' && $label !== 'Default Title' ? mb_substr($label, 0, 120) : null,
                'qty' => max(1, (int) ($line['quantity'] ?? 1)),
                'unit_price' => $skipAmounts ? ($variant !== null ? $variant->product->sell_price : 0) : (int) Money::parse((string) ($line['discountedUnitPriceAfterAllDiscountsSet']['shopMoney']['amount'] ?? '0')),
                'unit_cost' => $variant !== null ? $variant->product->cost_price : 0,
            ];
        }

        return $lines;
    }

    /**
     * The buyer: the one with this phone, the order's own customer, or a new customer. Blanks are filled, nothing the
     * shop saved is overwritten. Shopify may hide customer data (not approved yet): then the buyer is a placeholder.
     *
     * @param  array<string, mixed>  $node
     */
    private function resolveCustomer(array $node, ?Customer $current): Customer
    {
        $address = (array) ($node['shippingAddress'] ?? []);
        $buyer = (array) ($node['customer'] ?? []);
        $phone = PhoneNormalizer::normalizeMobile($buyer['phone'] ?? null)
            ?? PhoneNormalizer::normalizeMobile($address['phone'] ?? null)
            ?? PhoneNormalizer::normalizeMobile($node['phone'] ?? null);
        $name = trim((string) ($address['name'] ?? '')) ?: trim(((string) ($buyer['firstName'] ?? '')).' '.((string) ($buyer['lastName'] ?? '')));
        $name = $name !== '' ? mb_substr($name, 0, 120) : __('Shopify customer');
        $city = filled($address['city'] ?? null) ? mb_substr((string) $address['city'], 0, 80) : null;
        $street = $this->addressText($address);

        $customer = ($phone !== null ? Customer::query()->where('phone', $phone)->first() : null) ?? $current;

        if ($customer === null) {
            return Customer::create([
                'name' => $name,
                'stage' => CustomerStage::Customer,
                'phone' => $phone,
                'source_channel' => OrderChannel::Shopify,
                'city' => $city,
                'address' => $street,
            ]);
        }

        $phoneIsFree = $phone !== null && ! Customer::query()->where('phone', $phone)->whereKeyNot($customer->id)->exists();

        $customer->fill(array_filter([
            'phone' => $customer->phone === null && $phoneIsFree ? $phone : null,
            'city' => $customer->city === null ? $city : null,
            'address' => $customer->address === null ? $street : null,
        ], fn ($value): bool => $value !== null));
        $customer->stage = CustomerStage::Customer;
        $customer->save();

        return $customer;
    }

    /**
     * @param  array<string, mixed>  $address
     */
    private function addressText(array $address): ?string
    {
        $text = trim(implode(', ', array_filter([trim((string) ($address['address1'] ?? '')), trim((string) ($address['address2'] ?? ''))])));

        return $text !== '' ? mb_substr($text, 0, 255) : null;
    }

    /**
     * @param  array<int, mixed>  $gateways
     */
    private function isCashOnDelivery(array $gateways): bool
    {
        foreach ($gateways as $gateway) {
            $name = mb_strtolower((string) $gateway);

            if (str_contains($name, 'cash on delivery') || str_contains($name, 'cod') || str_contains($name, 'manual')) {
                return true;
            }
        }

        return false;
    }
}
