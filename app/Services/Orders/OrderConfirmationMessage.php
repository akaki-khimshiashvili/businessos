<?php

namespace App\Services\Orders;

use App\Models\ChatConversation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shop;
use App\Services\Channels\ChannelReplySender;
use App\Services\Channels\MetaApiException;
use App\Support\Money;
use Illuminate\Support\Facades\Log;

/**
 * When the team confirms an order, the buyer gets what they ordered and what it costs in their chat, by itself.
 *
 * It goes to the chat the order was made from, or else to the buyer's latest chat. Sent as an automatic message, so only
 * within Meta's 24-hour window; past it the team is told to write themselves.
 */
class OrderConfirmationMessage
{
    /** Marks the message in the chat, and keeps it from being sent twice for one order. */
    public const TAG = 'order_confirmed';

    public function __construct(private ChannelReplySender $sender) {}

    /**
     * @return bool|null True: sent. False: there is a chat but it cannot be written to now. Null: nothing to send (no
     *                   chat, a Shopify order, or already sent).
     */
    public function send(Order $order): ?bool
    {
        $chat = $order->isFromShopify() ? null : $this->chatFor($order);
        $shop = Shop::query()->find($order->shop_id);

        if ($chat === null || $shop === null || $this->alreadySent($chat, $order)) {
            return null;
        }

        $chat->load('channelConnection');

        // A buyer blocked from automatic replies hears from people only.
        if ($chat->isBlockedFromAi() || ! $chat->dmWindowOpen() || ! $chat->canReplyInApp()) {
            return false;
        }

        try {
            $this->sender->send($chat, $this->text($order, $shop, $chat->buyerLocale()), sender: null, byAssistant: true, assistantTag: self::TAG);
        } catch (MetaApiException $exception) {
            Log::warning('Order confirmation could not be sent', ['order' => $order->id, 'conversation' => $chat->id, 'error' => $exception->getMessage()]);

            return false;
        }

        return true;
    }

    private function chatFor(Order $order): ?ChatConversation
    {
        $linked = $order->chat_conversation_id === null ? null : ChatConversation::query()->find($order->chat_conversation_id);

        if ($linked?->isImported() === true) {
            return $linked;
        }

        // Typed in by the team (a phone order, say): the buyer's latest chat, if they have one.
        return $order->customer_id === null ? null : ChatConversation::query()
            ->where('customer_id', $order->customer_id)
            ->whereNotNull('channel_connection_id')
            ->whereNotNull('last_buyer_message_at')
            ->latest('last_buyer_message_at')
            ->first();
    }

    private function alreadySent(ChatConversation $chat, Order $order): bool
    {
        return collect($chat->messages)->contains(fn (array $message): bool => ($message['assistantTag'] ?? null) === self::TAG
            && preg_match('/#'.$order->number.'(?!\d)/', $message['text']) === 1);
    }

    private function text(Order $order, Shop $shop, string $locale): string
    {
        $money = fn (int $amount): string => Money::format($amount, $locale, $shop->currency());
        $items = $order->items()->get()->map(fn (OrderItem $item): string => '• '.$item->product_name
            .($item->variant_label === null ? '' : " ({$item->variant_label})")
            .' × '.$item->qty.' · '.$money($item->qty * $item->unit_price));
        $address = implode(', ', array_filter([$order->city, $order->delivery_address]));

        return implode("\n", array_filter([
            __('Your order #:number is confirmed ✅', ['number' => $order->number], $locale),
            '',
            ...$items->all(),
            $order->delivery_fee > 0 ? __('Delivery: :amount', ['amount' => $money($order->delivery_fee)], $locale) : null,
            $order->discount > 0 ? __('Discount: :amount', ['amount' => $money($order->discount)], $locale) : null,
            __('Total: :amount', ['amount' => $money($order->total)], $locale),
            '',
            $address === '' ? null : __('Address: :address', ['address' => $address], $locale),
            __('Payment: :method', ['method' => __($order->payment_type->label(), [], $locale)], $locale),
            __('Thank you!', [], $locale),
        ], fn (?string $line): bool => $line !== null));
    }
}
