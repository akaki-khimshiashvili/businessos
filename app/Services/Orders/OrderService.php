<?php

namespace App\Services\Orders;

use App\Enums\ChatStatus;
use App\Enums\Courier;
use App\Enums\CustomerStage;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates and edits orders. Status moves (and the stock that goes with them) live in OrderStatusService.
 *
 * @phpstan-type BuyerInput array{name: string, phone: string|null, instagram_handle: string|null, city: string|null, address: string|null}
 * @phpstan-type ItemInput array{variant_id: int|null, name: string|null, qty: int, unit_price: int}
 * @phpstan-type OrderInput array{
 *     customer_id: int|null,
 *     customer: BuyerInput,
 *     channel: OrderChannel,
 *     items: list<ItemInput>,
 *     delivery_fee: int,
 *     discount: int,
 *     payment_type: PaymentType,
 *     paid: bool,
 *     courier: Courier|null,
 *     delivery_address: string|null,
 *     city: string|null,
 *     note: string|null,
 * }
 */
class OrderService
{
    public function __construct(private OrderStatusService $statuses) {}

    /**
     * @param  OrderInput  $input
     * @param  bool  $confirm  Confirm straight away (takes the items from stock).
     *
     * @throws ValidationException When there is not enough stock to confirm.
     */
    public function create(Shop $shop, array $input, User $actor, bool $confirm = false, ?ChatConversation $conversation = null): Order
    {
        $order = DB::transaction(function () use ($shop, $input, $actor, $conversation): Order {
            if ($conversation !== null && Order::query()->where('chat_conversation_id', $conversation->id)->exists()) {
                throw ValidationException::withMessages(['chat' => __('An order was already made from this chat.')]);
            }

            $customer = $this->resolveCustomer($input);

            $order = new Order([
                'number' => $this->nextNumber($shop),
                'customer_id' => $customer->id,
                'channel' => $input['channel'],
                'status' => OrderStatus::New,
                'payment_type' => $input['payment_type'],
                'payment_status' => $input['paid'] && $input['payment_type'] !== PaymentType::Cod ? PaymentStatus::Paid : PaymentStatus::Unpaid,
                'courier' => $input['courier'],
                'delivery_address' => $input['delivery_address'] ?? $customer->address,
                'city' => $input['city'] ?? $customer->city,
                'note' => $input['note'],
                'chat_conversation_id' => $conversation?->id,
                'created_by' => $actor->id,
            ]);

            $this->fillItemsAndTotals($order, $input);

            $order->events()->create([
                'type' => 'created',
                'payload' => array_filter(['channel' => $order->channel->value, 'fromChat' => $conversation !== null ? true : null]),
                'actor_id' => $actor->id,
            ]);

            // The chat is answered by the order: it leaves the inbox's open piles.
            $conversation?->update(['status' => ChatStatus::Done, 'customer_id' => $conversation->customer_id ?? $customer->id]);

            return $order;
        });

        // Confirming is its own step (and its own timeline entry); if stock is short the order stays as "new".
        if ($confirm) {
            try {
                $order = $this->statuses->transition($order, OrderStatus::Confirmed, $actor);
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages([
                    'stock' => __('Order #:number was saved as new but not confirmed. :reason', ['number' => $order->number, 'reason' => collect($exception->errors())->flatten()->first()]),
                ])->redirectTo(route('orders.show', $order));
            }
        }

        return $order;
    }

    /**
     * Changes items, prices, the buyer or delivery details of an order that has not gone to the courier yet.
     * If its items are already off the shelf, the stock follows the change.
     *
     * @param  OrderInput  $input
     *
     * @throws ValidationException When the order is past editing or the new items are not in stock.
     */
    public function update(Order $order, array $input, User $actor): Order
    {
        return DB::transaction(function () use ($order, $input, $actor): Order {
            /** @var Order $locked */
            $locked = Order::query()->with('items')->lockForUpdate()->findOrFail($order->getKey());

            if (! $locked->status->isEditable()) {
                throw ValidationException::withMessages(['status' => __('This order has gone to the courier and can no longer be changed.')]);
            }

            $holdsStock = $locked->status->holdsStock() && ! $locked->isFromShopify();

            if ($holdsStock) {
                $this->statuses->putBackStock($locked->items);
            }

            $customer = $this->resolveCustomer($input);
            $before = $locked->total;

            $locked->fill([
                'customer_id' => $customer->id,
                'channel' => $input['channel'],
                'payment_type' => $input['payment_type'],
                'payment_status' => $this->paymentStatusAfterEdit($locked, $input),
                'courier' => $input['courier'],
                'delivery_address' => $input['delivery_address'] ?? $customer->address,
                'city' => $input['city'] ?? $customer->city,
                'note' => $input['note'],
            ]);

            $locked->items()->delete();
            $this->fillItemsAndTotals($locked, $input);

            if ($holdsStock) {
                $this->statuses->takeStock($locked->items()->get());
            }

            $locked->events()->create([
                'type' => 'edited',
                'payload' => $before !== $locked->total ? ['totalFrom' => $before, 'totalTo' => $locked->total] : null,
                'actor_id' => $actor->id,
            ]);

            return $locked;
        });
    }

    /**
     * @throws ValidationException When the status does not fit the payment type.
     */
    public function setPayment(Order $order, PaymentStatus $status, User $actor): Order
    {
        if (! in_array($status, PaymentStatus::for($order->payment_type), true)) {
            throw ValidationException::withMessages(['payment_status' => __('This does not fit how the order is paid.')]);
        }

        if ($order->payment_status === $status) {
            return $order;
        }

        return DB::transaction(function () use ($order, $status, $actor): Order {
            $from = $order->payment_status;
            $order->update(['payment_status' => $status]);
            $order->events()->create(['type' => 'payment_changed', 'payload' => ['from' => $from->value, 'to' => $status->value], 'actor_id' => $actor->id]);

            return $order;
        });
    }

    public function setTracking(Order $order, ?string $trackingNumber, User $actor): Order
    {
        $trackingNumber = $trackingNumber !== null && trim($trackingNumber) !== '' ? trim($trackingNumber) : null;

        if ($order->tracking_number === $trackingNumber) {
            return $order;
        }

        return DB::transaction(function () use ($order, $trackingNumber, $actor): Order {
            $order->update(['tracking_number' => $trackingNumber]);
            $order->events()->create(['type' => 'tracking_changed', 'payload' => ['tracking' => $trackingNumber], 'actor_id' => $actor->id]);

            return $order;
        });
    }

    /**
     * The next order number of the shop. The shop row is locked so two orders saved at once never share a number.
     */
    public function nextNumber(Shop $shop): int
    {
        /** @var Shop $locked */
        $locked = Shop::query()->lockForUpdate()->findOrFail($shop->id);
        $next = max($locked->order_seq, (int) Order::query()->max('number')) + 1;
        $locked->forceFill(['order_seq' => $next])->save();

        return $next;
    }

    /**
     * The buyer: the chosen customer, or the one with this phone, or a new customer.
     * Blank details are filled in from the order; what the shop already saved is never overwritten.
     * Someone who was only a potential customer has now bought, so they become a customer.
     *
     * @param  OrderInput  $input
     */
    private function resolveCustomer(array $input): Customer
    {
        $buyer = $input['customer'];

        $customer = ($input['customer_id'] !== null ? Customer::query()->find($input['customer_id']) : null)
            ?? ($buyer['phone'] !== null ? Customer::query()->where('phone', $buyer['phone'])->first() : null);

        if ($customer === null) {
            return Customer::create([
                'name' => $buyer['name'],
                'stage' => CustomerStage::Customer,
                'phone' => $buyer['phone'],
                'instagram_handle' => $buyer['instagram_handle'],
                'source_channel' => $input['channel'],
                'city' => $buyer['city'] ?? $input['city'],
                'address' => $buyer['address'] ?? $input['delivery_address'],
            ]);
        }

        $phoneIsFree = $buyer['phone'] !== null && ! Customer::query()->where('phone', $buyer['phone'])->whereKeyNot($customer->id)->exists();

        $customer->fill(array_filter([
            'phone' => $customer->phone === null && $phoneIsFree ? $buyer['phone'] : null,
            'instagram_handle' => $customer->instagram_handle === null ? $buyer['instagram_handle'] : null,
            'city' => $customer->city === null ? ($buyer['city'] ?? $input['city']) : null,
            'address' => $customer->address === null ? ($buyer['address'] ?? $input['delivery_address']) : null,
        ], fn ($value): bool => $value !== null));

        $customer->stage = CustomerStage::Customer;
        $customer->save();

        return $customer;
    }

    /**
     * Copies the lines onto the order with the catalog's current name and cost (so later changes don't rewrite history)
     * and works out the totals. Saves the order.
     *
     * @param  OrderInput  $input
     */
    private function fillItemsAndTotals(Order $order, array $input): void
    {
        $variantIds = array_values(array_filter(array_column($input['items'], 'variant_id')));
        $variants = ProductVariant::query()->with('product:id,name,cost_price')->whereKey($variantIds)->get()->keyBy('id');

        $lines = [];

        foreach ($input['items'] as $item) {
            $variant = $item['variant_id'] !== null ? $variants->get($item['variant_id']) : null;

            if ($item['variant_id'] !== null && $variant === null) {
                throw ValidationException::withMessages(['items' => __('One of the items is no longer in the catalog. Remove it and add it again.')]);
            }

            $label = $variant !== null ? implode(' / ', array_filter([$variant->size, $variant->color])) : '';

            $lines[] = [
                'variant_id' => $variant?->id,
                'product_name' => $variant !== null ? $variant->product->name : (string) $item['name'],
                'variant_label' => $label !== '' ? $label : null,
                'qty' => $item['qty'],
                'unit_price' => $item['unit_price'],
                'unit_cost' => $variant !== null ? $variant->product->cost_price : 0,
            ];
        }

        $subtotal = array_sum(array_map(fn (array $line): int => $line['qty'] * $line['unit_price'], $lines));
        $discount = min($input['discount'], $subtotal);

        $order->fill([
            'subtotal' => $subtotal,
            'discount' => $discount,
            'delivery_fee' => $input['delivery_fee'],
            'total' => $subtotal - $discount + $input['delivery_fee'],
        ])->save();

        $order->items()->createMany($lines);
    }

    /**
     * Switching how an order is paid resets a status that no longer fits (a "paid" transfer that became cash on delivery).
     *
     * @param  OrderInput  $input
     */
    private function paymentStatusAfterEdit(Order $order, array $input): PaymentStatus
    {
        $type = $input['payment_type'];

        if ($type !== PaymentType::Cod) {
            return $input['paid'] ? PaymentStatus::Paid : PaymentStatus::Unpaid;
        }

        return in_array($order->payment_status, PaymentStatus::for($type), true) ? $order->payment_status : PaymentStatus::Unpaid;
    }
}
