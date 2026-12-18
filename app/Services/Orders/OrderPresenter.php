<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\OrderItem;
use App\Models\Shop;
use App\Services\Auth\PhoneNormalizer;
use App\Support\Money;

/**
 * Turns orders into what the order screens show. Cost and profit are only included for people who may see money.
 */
class OrderPresenter
{
    public function __construct(private OrderMessages $messages) {}

    /**
     * A row in the list or a card on the board. Needs `customer` and `items` loaded.
     *
     * @return array<string, mixed>
     */
    public function listItem(Order $order): array
    {
        $locale = app()->getLocale();
        $first = $order->items->first();

        return [
            'id' => $order->id,
            'number' => $order->number,
            'shopifyName' => $order->shopify_name,
            'status' => $order->status->value,
            'next' => $order->status->next()?->value,
            // For the progress window that opens inside a list row.
            'transitions' => array_map(fn (OrderStatus $status): string => $status->value, $order->status->transitions()),
            'deliveredAt' => $order->delivered_at?->locale($locale)->translatedFormat('j F, H:i'),
            'channel' => $order->channel->value,
            'customerName' => $order->customer->name ?? __('No buyer'),
            'phone' => PhoneNormalizer::format($order->customer?->phone),
            'city' => $order->city,
            'isRisky' => $order->customer?->isRisky() ?? false,
            // "შავი კაბა (M)" and how many more lines there are.
            'summary' => $first !== null ? $this->itemLabel($first) : '',
            'moreItems' => max(0, $order->items->count() - 1),
            'itemsCount' => (int) $order->items->sum('qty'),
            'total' => $order->total,
            'paymentType' => $order->payment_type->value,
            'paymentStatus' => $order->payment_status->value,
            // Bank transfers and payment links that have not arrived yet: worth chasing before sending.
            'awaitingPayment' => $order->payment_type !== PaymentType::Cod && $order->payment_status === PaymentStatus::Unpaid && $order->status->isOpen(),
            'courier' => $order->courier?->value,
            'trackingNumber' => $order->tracking_number,
            'courierStatus' => $order->courier_status,
            'createdAt' => $order->created_at->locale($locale)->diffForHumans(),
            'date' => $order->created_at->locale($locale)->translatedFormat('j M, H:i'),
        ];
    }

    /**
     * The order page. Needs `customer`, `items`, `events.actor` and `creator` loaded.
     *
     * @return array<string, mixed>
     */
    public function detail(Order $order, Shop $shop, bool $showMoney): array
    {
        $locale = app()->getLocale();
        $cost = (int) $order->items->sum(fn (OrderItem $item): int => $item->qty * $item->unit_cost);
        $customer = $order->customer;

        return [
            ...$this->listItem($order),
            'isEditable' => $order->status->isEditable(),
            'paymentOptions' => array_map(fn (PaymentStatus $status): string => $status->value, PaymentStatus::for($order->payment_type)),
            'items' => $order->items->map(fn (OrderItem $item): array => [
                'id' => $item->id,
                'name' => $item->product_name,
                'variant' => $item->variant_label,
                'qty' => $item->qty,
                'unitPrice' => $item->unit_price,
                'lineTotal' => $item->qty * $item->unit_price,
                'fromCatalog' => $item->variant_id !== null,
            ])->values()->all(),
            'subtotal' => $order->subtotal,
            'discount' => $order->discount,
            'deliveryFee' => $order->delivery_fee,
            // Same definition as the Money screen: items minus discount minus what they cost; delivery passes through.
            'profit' => $showMoney ? $order->subtotal - $order->discount - $cost : null,
            'cost' => $showMoney ? $cost : null,
            'customer' => $customer === null ? null : [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => PhoneNormalizer::format($customer->phone),
                'phoneE164' => $customer->phone,
                'instagram' => $customer->instagram_handle,
                'isRisky' => $customer->isRisky(),
                'refusedCount' => $customer->refused_count,
                'ordersCount' => $customer->orders()->count(),
            ],
            'deliveryAddress' => $order->delivery_address,
            // How a Shopify order reaches the buyer: the option chosen at checkout, collected in person, or shipped by an outside service.
            'shippingMethod' => $order->shipping_method,
            'isPickup' => $order->is_pickup,
            'fulfilledElsewhere' => $order->fulfilled_elsewhere,
            'fulfillmentService' => $order->fulfillment_service,
            'note' => $order->note,
            'createdBy' => $order->creator?->name,
            'createdAtFull' => $order->created_at->locale($locale)->translatedFormat('j F Y, H:i'),
            'chatId' => $order->chat_conversation_id,
            // Newest first.
            'timeline' => $order->events->reverse()->map(fn (OrderEvent $event): array => $this->timelineEntry($event))->values()->all(),
            'messages' => [
                'ka' => $this->messages->all($order, $shop, 'ka'),
                'en' => $this->messages->all($order, $shop, 'en'),
            ],
        ];
    }

    /**
     * @return array{id: int, type: string, title: string, detail: string|null, actor: string|null, time: string, status: string|null}
     */
    private function timelineEntry(OrderEvent $event): array
    {
        $payload = $event->payload ?? [];
        $statusLabel = fn (mixed $value): string => mb_strtolower(__(OrderStatus::tryFrom((string) $value)?->label() ?? ''));
        $paymentLabel = fn (mixed $value): string => mb_strtolower(__(PaymentStatus::tryFrom((string) $value)?->label() ?? ''));

        [$title, $detail, $status] = match ($event->type) {
            'created' => [
                match (true) {
                    ! empty($payload['fromChat']) => __('Order created from a chat'),
                    ($payload['channel'] ?? null) === 'shopify' => __('Order came in from Shopify'),
                    default => __('Order created'),
                },
                null,
                OrderStatus::New->value,
            ],
            'status_changed' => [
                __('Marked :status', ['status' => $statusLabel($payload['to'] ?? '')]),
                isset($payload['tracking']) ? __('Tracking number :number', ['number' => $payload['tracking']]) : (isset($payload['note']) ? __((string) $payload['note']) : null),
                $payload['to'] ?? null,
            ],
            'sent_to_onway' => [__('Sent with Onway.ge'), isset($payload['tracking']) ? __('Tracking number :number', ['number' => $payload['tracking']]) : null, null],
            'onway_cancelled' => [__('Onway.ge delivery cancelled'), isset($payload['tracking']) ? __('Tracking number :number', ['number' => $payload['tracking']]) : null, null],
            'payment_changed' => [__('Payment: :status', ['status' => $paymentLabel($payload['to'] ?? '')]), null, null],
            'tracking_changed' => [
                ($payload['tracking'] ?? null) !== null ? __('Tracking number added') : __('Tracking number removed'),
                $payload['tracking'] ?? null,
                null,
            ],
            'edited' => [
                __('Order changed'),
                isset($payload['totalFrom'], $payload['totalTo']) ? __('Total :from → :to', ['from' => Money::format((int) $payload['totalFrom']), 'to' => Money::format((int) $payload['totalTo'])]) : null,
                null,
            ],
            default => [__('Updated'), null, null],
        };

        return [
            'id' => $event->id,
            'type' => $event->type,
            'title' => $title,
            'detail' => $detail,
            'actor' => $event->actor?->name,
            'time' => $event->created_at->locale(app()->getLocale())->translatedFormat('j M, H:i'),
            'status' => $status,
        ];
    }

    private function itemLabel(OrderItem $item): string
    {
        $label = $item->product_name.($item->variant_label !== null ? ' ('.$item->variant_label.')' : '');

        return $item->qty > 1 ? $label.' × '.$item->qty : $label;
    }
}
