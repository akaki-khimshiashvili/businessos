<?php

namespace App\Observers;

use App\Models\Order;
use App\Services\Leads\ShopLeads;

/**
 * However an order comes in (a chat, the form, Shopify), the buyer's lead ends with it.
 */
class OrderObserver
{
    public function __construct(private ShopLeads $leads) {}

    public function created(Order $order): void
    {
        $this->leads->ordered($order);
    }
}
