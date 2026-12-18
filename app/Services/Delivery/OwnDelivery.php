<?php

namespace App\Services\Delivery;

use App\Enums\Courier;
use App\Models\Order;
use App\Models\User;

/**
 * The shop's own delivery: nothing is sent anywhere, the owner marks the order sent and delivered by hand.
 */
class OwnDelivery implements DeliveryService
{
    public function courier(): Courier
    {
        return Courier::Manual;
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function sendsOnCreate(): bool
    {
        return false;
    }

    public function normalizeInput(array $input): array
    {
        return $input;
    }

    public function createRules(): array
    {
        return [];
    }

    public function createMessages(): array
    {
        return [];
    }

    public function orderOverrides(array $input): array
    {
        return [];
    }

    public function formOptions(): array
    {
        return [];
    }

    public function send(Order $order, User $actor, array $input): Order
    {
        return $order;
    }

    public function cancel(Order $order, User $actor): Order
    {
        return $order;
    }
}
