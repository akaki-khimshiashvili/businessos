<?php

namespace App\Notifications;

use App\Enums\StaffPermission;
use App\Models\Order;
use App\Models\Shop;

/**
 * An order came in from Shopify, without anyone on the team entering it.
 *
 * Keeps plain values, not the model (see StockAlertNotification).
 */
class OrderNotification extends ShopNotification
{
    /** @var array{kind: string, orderId: int, number: string, buyerName: string|null, total: int, currency: string} */
    private array $data;

    public function __construct(Order $order, Shop $shop)
    {
        parent::__construct($order->shop_id);

        $this->data = [
            'kind' => 'order',
            'orderId' => $order->id,
            'number' => $order->shopify_name ?? '#'.$order->number,
            'buyerName' => $order->customer?->name,
            'total' => $order->total,
            'currency' => $shop->currency()->value,
        ];
    }

    /**
     * @return array{kind: string, orderId: int, number: string, buyerName: string|null, total: int, currency: string}
     */
    public function toArray(object $notifiable): array
    {
        return $this->data;
    }

    public function requiredPermission(): StaffPermission
    {
        return StaffPermission::Orders;
    }
}
