<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shop;
use App\Support\Money;

/**
 * Ready-to-send messages for the buyer, filled in from the order: confirmation, payment details, shipped with
 * tracking, and a thank-you. Written in the buyer's language (Georgian by default); the shop reviews them before sending.
 *
 * The order must have its items and customer loaded.
 */
class OrderMessages
{
    public const LANGUAGES = ['ka', 'en'];

    /**
     * @return list<array{key: string, label: string, text: string, suggested: bool}>
     */
    public function all(Order $order, Shop $shop, string $language): array
    {
        $suggested = $this->suggested($order);

        $messages = [
            'confirmed' => ['Order confirmed', $this->confirmed($order, $shop, $language)],
            'payment' => ['Payment details', $this->payment($order, $language, $shop)],
            'sent' => ['Handed to courier', $this->sent($order, $shop, $language)],
            'thanks' => ['Thank you', $this->thanks($order, $shop, $language)],
        ];

        // Cash on delivery needs no payment details.
        if ($order->payment_type === PaymentType::Cod) {
            unset($messages['payment']);
        }

        $list = [];

        foreach ($messages as $key => [$label, $text]) {
            $list[] = ['key' => $key, 'label' => __($label), 'text' => $text, 'suggested' => $key === $suggested];
        }

        return $list;
    }

    /**
     * The message that fits where the order is now.
     */
    public function suggested(Order $order): string
    {
        $awaitingTransfer = $order->payment_type !== PaymentType::Cod && $order->payment_status === PaymentStatus::Unpaid;

        return match ($order->status) {
            OrderStatus::New, OrderStatus::Confirmed, OrderStatus::Packed => $awaitingTransfer ? 'payment' : 'confirmed',
            OrderStatus::Sent => 'sent',
            default => 'thanks',
        };
    }

    private function confirmed(Order $order, Shop $shop, string $lang): string
    {
        $tr = $this->translator($lang);
        $lines = [
            $this->greeting($order, $tr),
            $tr('Your order #:number is confirmed.', ['number' => (string) $order->number]),
            '',
            ...$this->itemLines($order, $lang),
        ];

        if ($order->delivery_fee > 0) {
            $lines[] = $tr('Delivery: :amount', ['amount' => Money::format($order->delivery_fee, $lang)]);
        }

        if ($order->discount > 0) {
            $lines[] = $tr('Discount: −:amount', ['amount' => Money::format($order->discount, $lang)]);
        }

        $lines[] = $tr('Total: :amount', ['amount' => Money::format($order->total, $lang)]);

        if (($address = $this->address($order)) !== '') {
            $lines[] = '';
            $lines[] = $tr('Delivery address: :address', ['address' => $address]);
        }

        $lines[] = match (true) {
            $order->payment_type === PaymentType::Cod => $tr('You pay the courier when it arrives.'),
            $order->payment_status->isSettled() => $tr('Payment received, thank you.'),
            default => $tr('We will send it once the payment arrives.'),
        };

        $lines[] = '';
        $lines[] = $tr('Thank you for choosing :shop!', ['shop' => $shop->name]);

        return implode("\n", $lines);
    }

    private function payment(Order $order, string $lang, Shop $shop): string
    {
        $tr = $this->translator($lang);
        $details = trim((string) ($shop->settings['payment_details'] ?? ''));

        return implode("\n", [
            $this->greeting($order, $tr),
            $tr('To pay for order #:number: :amount.', ['number' => (string) $order->number, 'amount' => Money::format($order->total, $lang)]),
            '',
            $tr('Bank account:'),
            $details !== '' ? $details : $tr('[add your bank details in Shop settings]'),
            '',
            $tr('Please write “Order #:number” in the payment description and send us a screenshot of the receipt.', ['number' => (string) $order->number]),
            $tr('We will send your order as soon as the payment arrives.'),
        ]);
    }

    private function sent(Order $order, Shop $shop, string $lang): string
    {
        $tr = $this->translator($lang);
        $lines = [
            $this->greeting($order, $tr),
            $tr('Your order #:number is on its way!', ['number' => (string) $order->number]),
        ];

        if ($order->courier !== null) {
            $lines[] = $tr('Courier: :courier', ['courier' => __($order->courier->label(), [], $lang)]);
        }

        $lines[] = $order->tracking_number !== null
            ? $tr('Tracking number: :number', ['number' => $order->tracking_number])
            : $tr('The courier will call you before delivery.');

        if ($order->payment_type === PaymentType::Cod && ! $order->payment_status->isSettled()) {
            $lines[] = $tr('Please have :amount ready for the courier.', ['amount' => Money::format($order->total, $lang)]);
        }

        $lines[] = '';
        $lines[] = $tr('Thank you for choosing :shop!', ['shop' => $shop->name]);

        return implode("\n", $lines);
    }

    private function thanks(Order $order, Shop $shop, string $lang): string
    {
        $tr = $this->translator($lang);

        return implode("\n", [
            $this->greeting($order, $tr),
            $tr('Thank you for your order! We hope you love it.'),
            $tr('If anything is not right, just write to us and we will sort it out.'),
            '',
            $tr('With love, :shop', ['shop' => $shop->name]),
        ]);
    }

    /**
     * "შავი კაბა (M / შავი) × 2 — 90 (in the shop's currency)"
     *
     * @return list<string>
     */
    private function itemLines(Order $order, string $lang): array
    {
        return $order->items->map(function (OrderItem $item) use ($lang): string {
            $label = $item->product_name.($item->variant_label !== null ? ' ('.$item->variant_label.')' : '');
            $quantity = $item->qty > 1 ? ' × '.$item->qty : '';

            return $label.$quantity.' — '.Money::format($item->qty * $item->unit_price, $lang);
        })->values()->all();
    }

    private function address(Order $order): string
    {
        return trim(implode(', ', array_filter([$order->city, $order->delivery_address])));
    }

    /**
     * @param  callable(string, array<string, string>=): string  $tr
     */
    private function greeting(Order $order, callable $tr): string
    {
        $name = $order->customer?->name;
        // Greet by first name, but not by an Instagram handle ("nino.b_92").
        $first = $name !== null && preg_match('/[._\d@]/', $name) !== 1 ? explode(' ', trim($name))[0] : null;

        return $first !== null && $first !== '' ? $tr('Hello, :name!', ['name' => $first]) : $tr('Hello!');
    }

    /**
     * @return callable(string, array<string, string>=): string
     */
    private function translator(string $lang): callable
    {
        return fn (string $key, array $replace = []): string => __($key, $replace, $lang);
    }
}
