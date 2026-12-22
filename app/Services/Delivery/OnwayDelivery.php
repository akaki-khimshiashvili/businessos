<?php

namespace App\Services\Delivery;

use App\Enums\Courier;
use App\Models\OnwayAccount;
use App\Models\Order;
use App\Models\User;
use App\Rules\MobileNumber;
use App\Rules\NoMarkup;
use App\Services\Onway\OnwayCities;
use App\Services\Onway\OnwayShipper;
use Closure;

/**
 * Onway.ge: the buyer's phone, the delivery city picked from Onway's own list, the address and the parcel weight are
 * needed; saving the order sends it to Onway. Wraps OnwayShipper, which holds the API details.
 */
class OnwayDelivery implements DeliveryService
{
    public function __construct(private OnwayShipper $shipper) {}

    public function courier(): Courier
    {
        return Courier::Onway;
    }

    public function isAvailable(): bool
    {
        return OnwayAccount::query()->first()?->isComplete() ?? false;
    }

    public function sendsOnCreate(): bool
    {
        return true;
    }

    public function normalizeInput(array $input): array
    {
        if (is_string($input['weight'] ?? null)) {
            $input['weight'] = str_replace(',', '.', trim($input['weight']));
        }

        return $input;
    }

    public function createRules(): array
    {
        return [
            'courier' => ['required', function (string $attribute, mixed $value, Closure $fail): void {
                if (! $this->isAvailable()) {
                    $fail(__('Connect your Onway.ge account first (Settings → Delivery).'));
                }
            }],
            'customer.phone' => ['required', 'string', new MobileNumber],
            'city' => ['required', 'string', new NoMarkup, 'max:80'],
            'delivery_address' => ['required', 'string', new NoMarkup, 'max:255'],
            'delivery.onway.city_id' => ['required', 'integer', function (string $attribute, mixed $value, Closure $fail): void {
                if (OnwayCities::find((int) $value) === null) {
                    $fail(__('Pick the delivery city from Onway’s list.'));
                }
            }],
            'delivery.onway.weight' => ['required', 'numeric', 'min:0.01', 'max:1000'],
            'delivery.onway.brittle' => ['boolean'],
        ];
    }

    public function createMessages(): array
    {
        return [
            'customer.phone.required' => __('Onway.ge needs the buyer’s phone number.'),
            'city.required' => __('Onway.ge needs the delivery city.'),
            'delivery_address.required' => __('Onway.ge needs the delivery address.'),
            'delivery.onway.city_id.required' => __('Pick the delivery city from Onway’s list.'),
            'delivery.onway.city_id.integer' => __('Pick the delivery city from Onway’s list.'),
            'delivery.onway.weight.required' => __('Pick the parcel weight.'),
            'delivery.onway.weight.numeric' => __('Enter the parcel weight in kg, like 1 or 0.5.'),
            'delivery.onway.weight.min' => __('The parcel must weigh more than 0 kg.'),
            'delivery.onway.weight.max' => __('The parcel can weigh at most 1000 kg.'),
        ];
    }

    /**
     * The order's city becomes the name of the Onway destination, so zone fees and the customer's city keep working.
     */
    public function orderOverrides(array $input): array
    {
        $city = OnwayCities::find((int) ($input['city_id'] ?? 0));

        return $city === null ? [] : ['city' => mb_substr($city['name'], 0, 80)];
    }

    public function formOptions(): array
    {
        return ['cities' => OnwayCities::all()];
    }

    public function send(Order $order, User $actor, array $input): Order
    {
        return $this->shipper->send($order, $actor, (float) $input['weight'], (bool) ($input['brittle'] ?? false), (int) $input['city_id']);
    }

    public function cancel(Order $order, User $actor): Order
    {
        return $this->shipper->cancel($order, $actor);
    }
}
