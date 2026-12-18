<?php

namespace App\Services\Delivery;

use App\Enums\Courier;

/**
 * The delivery services the app knows, looked up by the courier an order is shipped with.
 */
class DeliveryServices
{
    /**
     * @param  list<DeliveryService>  $services
     */
    public function __construct(private array $services) {}

    /**
     * Whether delivery services are switched on (config/features.php); when off none is found or available.
     */
    public static function enabled(): bool
    {
        return (bool) config('features.delivery_services');
    }

    public function for(Courier $courier): ?DeliveryService
    {
        if (! self::enabled()) {
            return null;
        }

        foreach ($this->services as $service) {
            if ($service->courier() === $courier) {
                return $service;
            }
        }

        return null;
    }

    /**
     * The services the shop can use now.
     *
     * @return list<DeliveryService>
     */
    public function available(): array
    {
        if (! self::enabled()) {
            return [];
        }

        return array_values(array_filter($this->services, fn (DeliveryService $service): bool => $service->isAvailable()));
    }
}
