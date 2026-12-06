<?php

namespace App\Services\Shopify;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Scopes\ShopScope;
use App\Models\ShopifyStore;
use Illuminate\Support\Facades\Log;

/**
 * Sends a status change made here on an order placed in Shopify to Shopify: "with the courier" and "delivered"
 * fulfill it (delivered also adds a "delivered" event to the fulfillment), "cancelled" cancels it and puts its items
 * back on Shopify's shelves. Orders an outside fulfillment service ships are left to it. Other statuses stay here. The state sent is remembered on the order, so the order coming
 * back from Shopify does not move it again.
 */
class ShopifyOrderPusher
{
    public function __construct(private ShopifyClient $shopify) {}

    /**
     * @throws ShopifyApiException When Shopify refuses or cannot be reached (the job tries again).
     */
    public function push(int $orderId): void
    {
        $order = Order::withoutGlobalScopes()->find($orderId);

        if ($order === null || ! $order->isFromShopify()) {
            return;
        }

        $store = ShopifyStore::withoutGlobalScope(ShopScope::class)->where('shop_id', $order->shop_id)->first();

        if ($store === null || $store->status === ShopifyStore::STATUS_ERROR || ! $store->canWriteOrders()) {
            return;
        }

        $status = $order->status;

        if (! in_array($status, [OrderStatus::Sent, OrderStatus::Delivered, OrderStatus::Cancelled], true) || $order->shopify_synced_status === $status->value) {
            return;
        }

        if ($status === OrderStatus::Cancelled) {
            $this->cancel($store, $order);
        } elseif ($order->fulfilled_elsewhere) {
            // Shopify lets only the outside service fulfill its orders; its own updates come back here by themselves.
            Log::info('Shopify order not fulfilled from here: an outside service ships it', ['order' => $order->id, 'service' => $order->fulfillment_service]);
        } else {
            $this->fulfill($store, $order, $status === OrderStatus::Delivered);
        }

        Order::withoutGlobalScopes()->whereKey($order->id)->update(['shopify_synced_status' => $status->value]);
    }

    /**
     * @throws ShopifyApiException
     */
    private function fulfill(ShopifyStore $store, Order $order, bool $delivered): void
    {
        $data = (array) ($this->shopify->graphql($store, <<<'GRAPHQL'
            query ($id: ID!) {
                order(id: $id) {
                    fulfillmentOrders(first: 10) { nodes { id status } }
                    fulfillments(first: 10) { id displayStatus }
                }
            }
            GRAPHQL, ['id' => $order->shopify_id])['order'] ?? []);

        $open = array_values(array_filter(
            array_map(fn (mixed $node): ?string => is_array($node) && in_array($node['status'] ?? null, ['OPEN', 'IN_PROGRESS'], true) ? (string) $node['id'] : null, (array) ($data['fulfillmentOrders']['nodes'] ?? [])),
        ));
        $fulfillments = array_values(array_filter((array) ($data['fulfillments'] ?? []), 'is_array'));

        if ($open !== []) {
            $fulfillment = ['lineItemsByFulfillmentOrder' => array_map(fn (string $id): array => ['fulfillmentOrderId' => $id], $open), 'notifyCustomer' => false];

            if (filled($order->tracking_number)) {
                $fulfillment['trackingInfo'] = ['number' => $order->tracking_number];
            }

            $result = (array) ($this->shopify->graphql($store, <<<'GRAPHQL'
                mutation ($fulfillment: FulfillmentInput!) {
                    fulfillmentCreate(fulfillment: $fulfillment) {
                        fulfillment { id displayStatus }
                        userErrors { field message }
                    }
                }
                GRAPHQL, ['fulfillment' => $fulfillment])['fulfillmentCreate'] ?? []);

            $this->failOnErrors($result['userErrors'] ?? [], 'fulfillmentCreate', $order);

            if (is_array($result['fulfillment'] ?? null) && is_string($result['fulfillment']['id'] ?? null)) {
                $fulfillments[] = $result['fulfillment'];
            }
        }

        // Shopify only takes a "delivered" event with the courier-app permission; without it "fulfilled" is the end state there.
        if (! $delivered || ! $store->hasScope('write_fulfillments')) {
            return;
        }

        foreach ($fulfillments as $fulfillment) {
            if (! is_string($fulfillment['id'] ?? null) || ($fulfillment['displayStatus'] ?? null) === 'DELIVERED') {
                continue;
            }

            $result = (array) ($this->shopify->graphql($store, <<<'GRAPHQL'
                mutation ($event: FulfillmentEventInput!) {
                    fulfillmentEventCreate(fulfillmentEvent: $event) {
                        fulfillmentEvent { id status }
                        userErrors { field message }
                    }
                }
                GRAPHQL, ['event' => ['fulfillmentId' => $fulfillment['id'], 'status' => 'DELIVERED']])['fulfillmentEventCreate'] ?? []);

            $this->failOnErrors($result['userErrors'] ?? [], 'fulfillmentEventCreate', $order);
        }
    }

    /**
     * @throws ShopifyApiException
     */
    private function cancel(ShopifyStore $store, Order $order): void
    {
        $result = (array) ($this->shopify->graphql($store, <<<'GRAPHQL'
            mutation ($id: ID!) {
                orderCancel(orderId: $id, reason: OTHER, refund: false, restock: true, notifyCustomer: false) {
                    job { id done }
                    orderCancelUserErrors { field message code }
                }
            }
            GRAPHQL, ['id' => $order->shopify_id])['orderCancel'] ?? []);

        $this->failOnErrors($result['orderCancelUserErrors'] ?? [], 'orderCancel', $order);
    }

    /**
     * An order Shopify already cancelled or fulfilled is as good as done; any other refusal is reported (the job tries again).
     *
     * @param  array<int, mixed>  $errors
     *
     * @throws ShopifyApiException
     */
    private function failOnErrors(array $errors, string $operation, Order $order): void
    {
        $messages = array_values(array_filter(array_map(fn (mixed $error): ?string => is_array($error) ? (string) ($error['message'] ?? '') : null, $errors)));

        if ($messages === []) {
            return;
        }

        foreach ($messages as $message) {
            if (preg_match('/already (been )?(cancel|fulfill|deliver)/i', $message) === 1) {
                return;
            }
        }

        Log::warning('Shopify order status not sent', ['order' => $order->id, 'operation' => $operation, 'errors' => $messages]);

        throw new ShopifyApiException(mb_strimwidth("Shopify refused {$operation}: ".implode('; ', $messages), 0, 250, '…'));
    }
}
