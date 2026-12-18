<?php

namespace App\Services\Onway;

use App\Enums\Courier;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\OnwayAccount;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\OrderStatusService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hands an order to Onway.ge and takes it back: builds the delivery order from the shop's pickup details and the
 * order, saves the tracking number Onway returns, and moves the order to "with courier".
 */
class OnwayShipper
{
    public const SUBMITTED = 'submitted';

    public const CANCELLED = 'cancelled';

    /** Onway's parcel weights in kg: a parcel is billed at the first one it fits in. */
    public const WEIGHT_BRACKETS = [0.5, 1, 5, 10, 15, 20, 30, 50, 70, 100, 150, 200, 250, 300, 500, 750, 1000];

    public function __construct(private OrderStatusService $statuses) {}

    /**
     * What the courier collects from the buyer, in tetri: the whole order when it is cash on delivery and unpaid.
     */
    public static function codAmount(Order $order): int
    {
        if ($order->payment_type !== PaymentType::Cod || in_array($order->payment_status, [PaymentStatus::Paid, PaymentStatus::CodReceived], true)) {
            return 0;
        }

        return max(0, $order->total);
    }

    /**
     * @param  float|null  $weight  Kilograms; worked out from the products when not given (see parcelWeightFor).
     * @param  int|null  $toCityId  Onway's id of the delivery city; found from the order's city name when not given.
     *
     * @throws ValidationException When the order cannot go to Onway.
     * @throws OnwayApiException When Onway refuses it; the order is left untouched.
     */
    public function send(Order $order, User $actor, ?float $weight = null, bool $fragile = false, ?int $toCityId = null): Order
    {
        $account = OnwayAccount::query()->first();

        if ($account === null || ! $account->isActive()) {
            throw ValidationException::withMessages(['onway' => __('Connect your Onway.ge account first (Settings → Delivery).')]);
        }

        $order->loadMissing(['customer', 'items.variant.product']);
        $this->assertCanSend($order);

        $weight ??= self::parcelWeightFor($order);

        if ($weight === null || $weight <= 0) {
            throw ValidationException::withMessages(['weight' => __('Pick the parcel weight first.')]);
        }

        if (self::snapWeight($weight) > 1000) {
            throw ValidationException::withMessages(['weight' => __('The parcel can weigh at most 1000 kg.')]);
        }

        if ($account->invoice_enabled === false && self::codAmount($order) > 0) {
            throw ValidationException::withMessages(['onway' => __('Onway.ge needs invoice billing for cash on delivery orders. Ask Onway to enable invoice payment for your account, then test the connection again.')]);
        }

        if (self::onwayPhone($account->pickup_phone) === null) {
            throw ValidationException::withMessages(['onway' => __('Onway.ge needs a 9-digit mobile number for the pickup. Fix it in Settings → Delivery.')]);
        }

        $lock = Cache::lock("onway-send:{$order->id}", 30);

        if (! $lock->get()) {
            throw ValidationException::withMessages(['onway' => __('This order is already being sent. Please wait a moment.')]);
        }

        try {
            $tracking = OnwayClient::for($account)->addOrder($this->payload($order, $account, self::snapWeight($weight), $fragile, $toCityId));
        } finally {
            $lock->release();
        }

        DB::transaction(function () use ($order, $tracking, $actor): void {
            $order->update(['courier' => Courier::Onway, 'tracking_number' => $tracking, 'courier_status' => self::SUBMITTED]);
            $order->events()->create(['type' => 'sent_to_onway', 'payload' => ['tracking' => $tracking, 'cod' => self::codAmount($order)], 'actor_id' => $actor->id]);
        });

        if (in_array($order->status, [OrderStatus::Confirmed, OrderStatus::Packed], true)) {
            try {
                $order = $this->statuses->transition($order, OrderStatus::Sent, $actor);
            } catch (ValidationException) {
                // The parcel is with Onway either way; the status can be moved by hand.
            }
        }

        return $order->refresh();
    }

    /**
     * The parcel weight in kilograms, as Onway bills it (see snapWeight): the sum of quantity x the product's weight over
     * the order lines, snapped up to Onway's bracket (0.3 x 2 + 0.5 = 1.1 becomes 5). It is only known when every line is a
     * catalog product with a weight; otherwise it is null and the owner must say what the parcel weighs. It is never guessed.
     * The form on the new-order page uses the same rule.
     */
    public static function parcelWeightFor(Order $order): ?float
    {
        $order->loadMissing('items.variant.product');

        if ($order->items->isEmpty() || self::unweightedItems($order) !== []) {
            return null;
        }

        return self::snapWeight($order->items->sum(fn ($item): float => (float) $item->variant->product->weight_kg * $item->qty));
    }

    /**
     * The names of the order lines with no known weight (typed-in items, and products without a weight).
     *
     * @return list<string>
     */
    public static function unweightedItems(Order $order): array
    {
        $order->loadMissing('items.variant.product');

        return $order->items
            ->filter(fn ($item): bool => $item->variant?->product?->weight_kg === null)
            ->map(fn ($item): string => $item->product_name)
            ->values()
            ->all();
    }

    /**
     * Onway bills by weight brackets: up to 0.5, 1, 5, 10, 15, 20, 30, 50, 70, 100, 150, 200, 250, 300, 500, 750 or 1000 kg.
     * The weight is rounded to 3 decimals first so float noise (0.5000000001) does not jump a bracket, then snapped up to
     * the next bracket. Above 1000 kg there is no bracket: it is returned as it is and refused. The order form mirrors this.
     */
    public static function snapWeight(float $kg): float
    {
        $kg = round($kg, 3);

        foreach (self::WEIGHT_BRACKETS as $bracket) {
            if ($kg <= $bracket) {
                return (float) $bracket;
            }
        }

        return $kg;
    }

    /**
     * A phone as Onway asks for it: the 9-digit local mobile number, without +995, spaces or a leading 0. Null when it
     * is not one.
     */
    public static function onwayPhone(?string $phone): ?string
    {
        $digits = (string) preg_replace('/\D+/', '', (string) $phone);

        if (str_starts_with($digits, '995') && strlen($digits) === 12) {
            $digits = substr($digits, 3);
        } elseif (str_starts_with($digits, '0') && strlen($digits) === 10) {
            $digits = substr($digits, 1);
        }

        return strlen($digits) === 9 ? $digits : null;
    }

    /**
     * @throws ValidationException When the order is not with Onway.
     * @throws OnwayApiException When Onway refuses the cancellation; nothing changes here.
     */
    public function cancel(Order $order, User $actor): Order
    {
        $account = OnwayAccount::query()->first();

        if ($account === null) {
            throw ValidationException::withMessages(['onway' => __('Connect your Onway.ge account first (Settings → Delivery).')]);
        }

        if (! $this->isWithOnway($order)) {
            throw ValidationException::withMessages(['onway' => __('This order is not with Onway.ge.')]);
        }

        $tracking = (string) $order->tracking_number;
        OnwayClient::for($account)->cancelOrder($tracking, (string) $order->number);

        DB::transaction(function () use ($order, $tracking, $actor): void {
            $order->update(['courier_status' => self::CANCELLED]);
            $order->events()->create(['type' => 'onway_cancelled', 'payload' => ['tracking' => $tracking], 'actor_id' => $actor->id]);
        });

        return $order;
    }

    /**
     * Whether the order is currently with Onway (sent, and not cancelled there since).
     */
    public function isWithOnway(Order $order): bool
    {
        return $order->courier === Courier::Onway
            && filled($order->tracking_number)
            && $order->courier_status !== self::CANCELLED;
    }

    /**
     * @throws ValidationException
     */
    private function assertCanSend(Order $order): void
    {
        $problem = match (true) {
            filled($order->tracking_number) && $order->courier_status !== self::CANCELLED => __('This order already has a tracking number.'),
            $order->is_pickup => __('The buyer collects this order in person, so there is nothing to deliver.'),
            $order->fulfilled_elsewhere => __('An outside fulfillment service ships this order.'),
            in_array($order->status, [OrderStatus::Delivered, OrderStatus::Returned, OrderStatus::Cancelled], true) => __('This order is already finished.'),
            blank($order->customer?->name) || blank($order->customer?->phone) => __('Add the buyer’s name and phone to the order first.'),
            self::onwayPhone($order->customer?->phone) === null => __('Onway.ge needs a 9-digit mobile number.'),
            blank($order->delivery_address) || blank($order->city ?? $order->customer?->city) => __('Add the delivery city and address to the order first.'),
            default => null,
        };

        if ($problem !== null) {
            throw ValidationException::withMessages(['onway' => $problem]);
        }
    }

    /**
     * A city as Onway wants it: its id (from its own list; found from the name when it is not known), and only when the
     * name matches nothing, the name as text.
     *
     * @return array<string, int|string>
     */
    private static function cityFields(string $prefix, ?int $id, string $name): array
    {
        $id ??= OnwayCities::matchByName($name)['id'] ?? null;

        return $id !== null ? ["{$prefix}_city_id" => $id] : ["{$prefix}_city" => $name];
    }

    /**
     * The `add` fields (money in lari with 2 decimals).
     *
     * @return array<string, mixed>
     */
    private function payload(Order $order, OnwayAccount $account, float $weight, bool $fragile, ?int $toCityId): array
    {
        $cod = self::codAmount($order);
        $customer = $order->customer;
        // The courier fee is always paid by the shop owner, never by the buyer: cash on delivery goes on the shop's invoice
        // (3/3, the buyer pays only the order price), and an order that is already paid is billed to the sender (1/1) or
        // also by invoice when the account has it. Never payer 2 or receiver_shipprice_pay.
        $invoice = $cod > 0 || $account->invoice_enabled === true;

        $fields = [
            ...self::cityFields('from', $account->pickup_city_id, $account->pickup_city),
            'from_name' => $account->pickup_name,
            'from_phone' => (string) self::onwayPhone($account->pickup_phone),
            'from_address' => $account->pickup_address,
            ...self::cityFields('to', $toCityId, (string) ($order->city ?? $customer?->city)),
            'to_name' => (string) $customer?->name,
            'to_phone' => (string) self::onwayPhone($customer?->phone),
            'to_address' => (string) $order->delivery_address,
            'payment' => $invoice ? 3 : 1,
            'payer' => $invoice ? 3 : 1,
            'weight' => number_format($weight, 2, '.', ''),
            'quantity' => max(1, (int) $order->items->sum('qty')),
            'service_level' => 1,
            'order_number' => (string) $order->number,
            'order_detail' => mb_substr($order->items->map(fn ($item): string => $item->product_name.' × '.$item->qty)->implode(', '), 0, 250),
            'brittle' => $fragile ? 1 : 0,
            'receiver_shipprice_pay' => 0,
        ];

        if (filled($account->pickup_company)) {
            $fields['from_company'] = $account->pickup_company;
        }

        if ($cod > 0) {
            $fields['order_price'] = number_format($cod / 100, 2, '.', '');
        }

        return $fields;
    }
}
