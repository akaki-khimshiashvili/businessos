<?php

namespace App\Observers;

use App\Events\OrderUpdated;
use App\Models\Order;
use App\Services\Leads\ShopLeads;

/**
 * However an order comes in (a chat, the form, Shopify), the buyer's lead ends with it, and open pages show it at once.
 */
class OrderObserver
{
    public function __construct(private ShopLeads $leads) {}

    public function created(Order $order): void
    {
        $this->leads->ordered($order);
        OrderUpdated::dispatch($order->shop_id, $order->id);
    }

    public function updated(Order $order): void
    {
        if ($order->wasChanged(['status', 'payment_status', 'total'])) {
            OrderUpdated::dispatch($order->shop_id, $order->id);
        }
    }
}
