<?php

namespace App\Services\Exports;

use App\Enums\OrderStatus;
use App\Models\Expense;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Money\FinanceReport;
use Carbon\CarbonImmutable;

/**
 * The Money screen for one period as an Excel file, for the owner or their accountant:
 * a summary (same numbers as the screen), every delivered order with its profit, returns and the expenses.
 * Must run with the shop as the current shop (queries are tenant-scoped).
 */
class MoneyExport
{
    public function __construct(private FinanceReport $report) {}

    /**
     * @return array{path: string, from: CarbonImmutable, to: CarbonImmutable}
     */
    public function build(string $range, int $offset, CarbonImmutable $now): array
    {
        [$from, $to] = $this->report->bounds($range, $offset, $now);
        $summary = $this->report->summary($from, $to);
        $gel = XlsxWorkbook::gel(...);

        $workbook = (new XlsxWorkbook)->sheet(__('Summary'), [__('What'), __('Amount')], [
            [__('Period'), $from->toDateString().' – '.$to->toDateString()],
            [__('Revenue'), $gel($summary['revenue'])],
            [__('Product cost'), $gel($summary['productCost'])],
            [__('Gross profit'), $gel($summary['grossProfit'])],
            [__('Lost on returns'), $gel($summary['returns'])],
            [__('Expenses'), $gel($summary['expenses'])],
            [__('Profit'), $gel($summary['profit'])],
            [__('Orders'), $summary['orders']],
            [__('Delivered'), $summary['delivered']],
            [__('Returned'), $summary['returned']],
            [__('Cancelled'), $summary['cancelled']],
            [__('Average order'), $gel($summary['averageOrder'])],
            [__('Return rate, %'), $summary['returnRate']],
        ], [28, 26]);

        $delivered = Order::query()
            ->with(['customer', 'items'])
            ->where('status', OrderStatus::Delivered)
            ->whereBetween('delivered_at', [$from, $to])
            ->orderBy('delivered_at');

        $workbook->sheet(__('Delivered orders'), [
            __('Order'), __('Delivered'), __('Buyer'), __('Revenue'), __('Product cost'), __('Profit'), __('Delivery'), __('Total'), __('Payment'), __('Payment status'),
        ], (function () use ($delivered, $gel) {
            foreach ($delivered->lazy(500) as $order) {
                /** @var Order $order */
                $cost = (int) $order->items->sum(fn (OrderItem $item): int => $item->qty * $item->unit_cost);
                $revenue = $order->subtotal - $order->discount;

                yield [
                    $order->number,
                    $order->delivered_at?->format('Y-m-d'),
                    $order->customer?->name,
                    $gel($revenue),
                    $gel($cost),
                    $gel($revenue - $cost),
                    $gel($order->delivery_fee),
                    $gel($order->total),
                    __($order->payment_type->label()),
                    __($order->payment_status->label()),
                ];
            }
        })(), [9, 12, 22, 12, 13, 12, 10, 12, 18, 20]);

        $workbook->sheet(__('Returns'), [__('Order'), __('Returned'), __('Buyer'), __('Lost delivery fee')], (function () use ($from, $to, $gel) {
            $returned = Order::query()->with('customer')->where('status', OrderStatus::Returned)->whereBetween('updated_at', [$from, $to])->orderBy('updated_at');

            foreach ($returned->lazy(500) as $order) {
                /** @var Order $order */
                yield [$order->number, $order->updated_at->format('Y-m-d'), $order->customer?->name, $gel($order->delivery_fee)];
            }
        })(), [9, 12, 22, 16]);

        $workbook->sheet(__('Expenses'), [__('Date'), __('Category'), __('Amount'), __('Note')], (function () use ($from, $to, $gel) {
            $expenses = Expense::query()->whereBetween('date', [$from->toDateString(), $to->toDateString()])->orderBy('date')->orderBy('id');

            foreach ($expenses->lazy(500) as $expense) {
                /** @var Expense $expense */
                yield [$expense->date->toDateString(), __($expense->category->label()), $gel($expense->amount), $expense->note];
            }
        })(), [12, 16, 12, 40]);

        return ['path' => $workbook->save(), 'from' => $from, 'to' => $to];
    }
}
