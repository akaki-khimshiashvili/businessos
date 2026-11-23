<?php

namespace App\Services\Exports;

use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Orders\OrderListFilters;

/**
 * The order list as an Excel file, with the same filters as the screen. Cost and profit only for the owner.
 * Must run with the shop as the current shop (queries are tenant-scoped).
 */
class OrdersExport
{
    /**
     * @param  array<string, mixed>  $filters  Validated with OrderListFilters::rules().
     * @return string Path of the finished .xlsx file.
     */
    public function build(array $filters, bool $withMoney): string
    {
        $query = OrderListFilters::applyStatus(
            OrderListFilters::apply(Order::query(), $filters),
            (string) ($filters['status'] ?? 'active'),
        )->with(['customer', 'items']);

        $headers = [
            __('Order'), __('Date'), __('Status'), __('Buyer'), __('Phone'), __('City'), __('Address'), __('Channel'),
            __('Items'), __('Pieces'), __('Items total'), __('Discount'), __('Delivery'), __('Total'),
            __('Payment'), __('Payment status'), __('Courier'), __('Tracking number'), __('Delivered'), __('Note'),
        ];
        $widths = [9, 17, 14, 22, 17, 14, 30, 12, 44, 8, 12, 10, 10, 12, 18, 20, 16, 18, 17, 30];

        if ($withMoney) {
            array_push($headers, __('Cost'), __('Profit'));
            array_push($widths, 12, 12);
        }

        $rows = (function () use ($query, $withMoney) {
            foreach ($query->lazyByIdDesc(500) as $order) {
                /** @var Order $order */
                $cost = (int) $order->items->sum(fn (OrderItem $item): int => $item->qty * $item->unit_cost);

                $row = [
                    $order->number,
                    $order->created_at->format('Y-m-d H:i'),
                    __($order->status->label()),
                    $order->customer?->name,
                    PhoneNormalizer::format($order->customer?->phone),
                    $order->city,
                    $order->delivery_address,
                    __($order->channel->label()),
                    $order->items->map(fn (OrderItem $item): string => $item->product_name.($item->variant_label ? ' ('.$item->variant_label.')' : '').' × '.$item->qty)->implode('; '),
                    (int) $order->items->sum('qty'),
                    XlsxWorkbook::gel($order->subtotal),
                    XlsxWorkbook::gel($order->discount),
                    XlsxWorkbook::gel($order->delivery_fee),
                    XlsxWorkbook::gel($order->total),
                    __($order->payment_type->label()),
                    __($order->payment_status->label()),
                    $order->courier !== null ? __($order->courier->label()) : null,
                    $order->tracking_number,
                    $order->delivered_at?->format('Y-m-d H:i'),
                    $order->note,
                ];

                if ($withMoney) {
                    // Same definition as the order page: items minus discount minus what they cost.
                    array_push($row, XlsxWorkbook::gel($cost), XlsxWorkbook::gel($order->subtotal - $order->discount - $cost));
                }

                yield $row;
            }
        })();

        return (new XlsxWorkbook)->sheet(__('Orders'), $headers, $rows, $widths)->save();
    }
}
