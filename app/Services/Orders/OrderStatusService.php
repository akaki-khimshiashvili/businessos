<?php

namespace App\Services\Orders;

use App\Enums\HandoffReason;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Events\ChatUpdated;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\User;
use App\Services\Shopify\ShopifyPushes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves orders through their lifecycle and keeps everything that depends on it right, in one transaction:
 *
 * - Stock: taken when an order is confirmed (or goes straight to packed/sent), put back on cancel, return or reopen.
 *   Orders placed in Shopify are left out: Shopify counted their stock, and the stock sync brings it here.
 * - Customer: "spent" grows on delivery; a return counts as a refused delivery (two of them flag the buyer as risky).
 * - Cash on delivery: delivering it means the courier now holds the buyer's cash.
 * - Timeline: every change is written to order_events with who made it.
 * - Chat: once someone confirms an order made from a chat, that chat is the assistant's again (see giveChatBack).
 */
class OrderStatusService
{
    /**
     * @param  string|null  $trackingNumber  Saved with the move (usually when the order is sent).
     *
     * @throws ValidationException When the move is not allowed or there is not enough stock.
     */
    public function transition(Order $order, OrderStatus $to, ?User $actor, ?string $trackingNumber = null, ?string $note = null): Order
    {
        $moved = false;

        $result = DB::transaction(function () use ($order, $to, $actor, $trackingNumber, $note, &$moved): Order {
            /** @var Order $locked Re-read under a lock, so two people tapping at once cannot double-count stock. */
            $locked = Order::query()->with('items')->lockForUpdate()->findOrFail($order->getKey());
            $from = $locked->status;

            if ($from === $to) {
                return $locked;
            }

            if (! $from->canMoveTo($to)) {
                throw ValidationException::withMessages([
                    'status' => __('A :from order cannot be marked :to.', ['from' => mb_strtolower(__($from->label())), 'to' => mb_strtolower(__($to->label()))]),
                ]);
            }

            if (! $locked->isFromShopify() && ! $from->holdsStock() && $to->holdsStock()) {
                $this->takeStock($locked->items);
            }

            if (! $locked->isFromShopify() && $from->holdsStock() && ! $to->holdsStock()) {
                $this->putBackStock($locked->items);
            }

            $this->updateCustomer($locked, $from, $to);
            $payment = $this->paymentAfter($locked, $from, $to);

            $locked->status = $to;
            $locked->payment_status = $payment;

            if ($to === OrderStatus::Delivered) {
                $locked->delivered_at ??= now();
            } elseif ($to !== OrderStatus::Returned) {
                // Not (or no longer) delivered: it does not count as revenue. A return keeps the date it was delivered.
                $locked->delivered_at = null;
            }

            if ($trackingNumber !== null && trim($trackingNumber) !== '') {
                $locked->tracking_number = trim($trackingNumber);
            }

            $locked->save();

            $locked->events()->create([
                'type' => 'status_changed',
                'payload' => array_filter([
                    'from' => $from->value,
                    'to' => $to->value,
                    'tracking' => $trackingNumber !== null && trim($trackingNumber) !== '' ? trim($trackingNumber) : null,
                    'note' => $note,
                ]),
                'actor_id' => $actor?->id,
            ]);

            $moved = true;

            return $locked;
        });

        if ($moved && $result->isFromShopify()) {
            app(ShopifyPushes::class)->orderStatus($result);
        }

        if ($moved && $to === OrderStatus::Confirmed && $actor !== null) {
            $this->giveChatBack($result);
        }

        return $result;
    }

    /**
     * The team took the order in the chat and confirmed it: their part is done, so the assistant answers this buyer
     * again. Nothing is sent now; it waits for the buyer to write. Someone from the team writing again takes it back.
     */
    private function giveChatBack(Order $order): void
    {
        $chat = $order->chat_conversation_id === null ? null : ChatConversation::query()->find($order->chat_conversation_id);

        if ($chat === null || ! $chat->isImported() || $chat->isBlockedFromAi() || Shop::query()->find($order->shop_id)?->aiRepliesEnabled() !== true) {
            return;
        }

        // Something they raised after ordering (a problem, asking for a person) is still the team's to sort out.
        if (in_array($chat->handoff_reason, [HandoffReason::Return, HandoffReason::Requested], true) && $chat->handoff_at?->gt($order->created_at) === true) {
            return;
        }

        $chat->resumeAi();
        $chat->save();

        ChatUpdated::dispatch($order->shop_id, $chat->id);
    }

    /**
     * Takes order lines off the shelf. Lines typed by hand (not from the catalog) have no stock to take.
     *
     * @param  iterable<OrderItem>  $items
     *
     * @throws ValidationException When a size/color does not have enough left.
     */
    public function takeStock(iterable $items): void
    {
        $needed = $this->quantitiesByVariant($items);

        if ($needed === []) {
            return;
        }

        $variants = ProductVariant::query()->with('product:id,name')->whereKey(array_keys($needed))->lockForUpdate()->get()->keyBy('id');
        $short = [];

        foreach ($needed as $variantId => $quantity) {
            $variant = $variants->get($variantId);

            // A variant deleted from the catalog since the order was taken: nothing on the shelf to count.
            if ($variant === null) {
                continue;
            }

            if ($variant->stock_qty < $quantity) {
                $short[] = __(':item: :count left', ['item' => $this->variantName($variant), 'count' => max(0, $variant->stock_qty)]);
            }
        }

        if ($short !== []) {
            throw ValidationException::withMessages([
                'stock' => __('Not enough in stock. :items. Change the order or update the stock first.', ['items' => implode('; ', $short)]),
            ]);
        }

        foreach ($needed as $variantId => $quantity) {
            $variant = $variants->get($variantId);

            if ($variant !== null) {
                // Saved one by one (not a bulk update) so the "running low" alert can fire.
                $variant->stock_qty -= $quantity;
                $variant->save();
            }
        }
    }

    /**
     * Puts order lines back on the shelf.
     *
     * @param  iterable<OrderItem>  $items
     */
    public function putBackStock(iterable $items): void
    {
        $returned = $this->quantitiesByVariant($items);

        if ($returned === []) {
            return;
        }

        $variants = ProductVariant::query()->whereKey(array_keys($returned))->lockForUpdate()->get();

        foreach ($variants as $variant) {
            $variant->stock_qty += $returned[$variant->id];
            $variant->save();
        }
    }

    /**
     * @param  iterable<OrderItem>  $items
     * @return array<int, int> variant id => quantity
     */
    private function quantitiesByVariant(iterable $items): array
    {
        $quantities = [];

        foreach ($items as $item) {
            if ($item->variant_id !== null) {
                $quantities[$item->variant_id] = ($quantities[$item->variant_id] ?? 0) + $item->qty;
            }
        }

        return $quantities;
    }

    private function variantName(ProductVariant $variant): string
    {
        $details = array_filter([$variant->size, $variant->color]);

        return $variant->product->name.($details === [] ? '' : ' ('.implode(', ', $details).')');
    }

    private function updateCustomer(Order $order, OrderStatus $from, OrderStatus $to): void
    {
        if ($order->customer_id === null) {
            return;
        }

        $customer = Customer::query()->lockForUpdate()->find($order->customer_id);

        if ($customer === null) {
            return;
        }

        if ($to === OrderStatus::Delivered) {
            $customer->total_spent += $order->total;
        } elseif ($from === OrderStatus::Delivered) {
            $customer->total_spent = max(0, $customer->total_spent - $order->total);
        }

        if ($to === OrderStatus::Returned) {
            $customer->refused_count++;
        } elseif ($from === OrderStatus::Returned) {
            $customer->refused_count = max(0, $customer->refused_count - 1);
        }

        $customer->save();
    }

    /**
     * Delivering a cash-on-delivery order means the courier took the buyer's cash; undoing the delivery undoes that.
     */
    private function paymentAfter(Order $order, OrderStatus $from, OrderStatus $to): PaymentStatus
    {
        if ($order->payment_type !== PaymentType::Cod) {
            return $order->payment_status;
        }

        if ($to === OrderStatus::Delivered && $order->payment_status === PaymentStatus::Unpaid) {
            return PaymentStatus::CodCollectedByCourier;
        }

        if ($from === OrderStatus::Delivered && $order->payment_status === PaymentStatus::CodCollectedByCourier) {
            return PaymentStatus::Unpaid;
        }

        return $order->payment_status;
    }
}
