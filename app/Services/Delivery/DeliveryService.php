<?php

namespace App\Services\Delivery;

use App\Enums\Courier;
use App\Models\Order;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * One way an order reaches the buyer (the shop's own delivery, Onway.ge, ...). The create-order form follows the chosen
 * service's own way: its extra fields, its extra rules, and what happens when the order is saved.
 *
 * Adding a delivery service:
 *  1. Add a case to App\Enums\Courier (value, label) and to COURIERS in resources/js/Components/orders/shared.tsx.
 *  2. Write a class implementing this interface in app/Services/Delivery (wrap the service's API client; failures throw
 *     DeliveryException, bad input throws ValidationException).
 *  3. Register it in the DeliveryServices singleton in AppServiceProvider.
 *  4. Write its form fields as a component in resources/js/Components/orders/delivery (props: DeliveryFieldsProps) and add
 *     one entry for the courier to the registry in resources/js/Components/orders/delivery/registry.ts. Its values live
 *     under form.data.delivery[courier] and are sent as delivery.<courier>.*; its rules validate those keys.
 *  5. Add feature tests: rules, the exact request it sends, and a failure that keeps the order.
 * Nothing in the generic order form, SaveOrderRequest or OrderController changes.
 */
interface DeliveryService
{
    public function courier(): Courier;

    /**
     * Whether the shop can use it now (an account is connected and complete). Only available services are offered.
     */
    public function isAvailable(): bool;

    /**
     * Whether saving a new order with this service also hands it to the service (false: nothing to send, like own delivery).
     */
    public function sendsOnCreate(): bool;

    /**
     * The service's input cleaned before it is validated (a weight typed "2,5" becomes "2.5").
     *
     * @param  array<string, mixed>  $input  The `delivery.<courier>` input as sent.
     * @return array<string, mixed>
     */
    public function normalizeInput(array $input): array;

    /**
     * Extra validation rules for creating an order with this service: its own `delivery.<courier>.*` input, and any base
     * field it needs (a phone, an address). Keys given here replace the generic rule of the same key.
     *
     * @return array<string, mixed>
     */
    public function createRules(): array;

    /**
     * @return array<string, string>
     */
    public function createMessages(): array;

    /**
     * Changes to the order's own fields that follow from the service's input (e.g. the city name picked from its list).
     *
     * @param  array<string, mixed>  $input  The validated `delivery.<courier>` input.
     * @return array<string, mixed>
     */
    public function orderOverrides(array $input): array;

    /**
     * What the order form needs from the service (e.g. its cities and weights). Only loaded when the service is available.
     *
     * @return array<string, mixed>
     */
    public function formOptions(): array;

    /**
     * Hands the saved order to the service.
     *
     * @param  array<string, mixed>  $input  The validated `delivery.<courier>` input.
     *
     * @throws DeliveryException When the service refuses it; the order is left untouched.
     * @throws ValidationException When the order cannot be sent.
     */
    public function send(Order $order, User $actor, array $input): Order;

    /**
     * @throws DeliveryException
     * @throws ValidationException
     */
    public function cancel(Order $order, User $actor): Order;
}
