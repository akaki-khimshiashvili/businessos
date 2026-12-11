<?php

namespace App\Services\Orders;

use App\Enums\Courier;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

/**
 * The filters of the order list, shared by the list screen and its Excel export so both show the same orders.
 */
class OrderListFilters
{
    public const PERIODS = ['today', 'week', 'month'];

    public const PAYMENT_FILTERS = ['awaiting', 'with_courier', 'settled'];

    /** Columns the list can be sorted by; "date" (newest first) is the default. */
    public const SORTS = ['date', 'number', 'customer', 'items', 'total', 'status'];

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'status' => ['nullable', Rule::in(['active', 'all', 'history', ...OrderStatus::values()])],
            'period' => ['nullable', Rule::in(self::PERIODS)],
            'courier' => ['nullable', Rule::enum(Courier::class)],
            'payment' => ['nullable', Rule::in(self::PAYMENT_FILTERS)],
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(self::SORTS)],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
        ];
    }

    /**
     * Everything but the status (the status tiles count within the other filters).
     *
     * @param  Builder<Order>  $query
     * @param  array<string, mixed>  $filters
     * @return Builder<Order>
     */
    public static function apply(Builder $query, array $filters): Builder
    {
        $now = now();

        return $query
            ->search(trim((string) ($filters['q'] ?? '')))
            ->when(($filters['period'] ?? null) !== null, fn (Builder $query) => $query->where('created_at', '>=', match ($filters['period']) {
                'today' => $now->copy()->startOfDay(),
                'week' => $now->copy()->subDays(6)->startOfDay(),
                default => $now->copy()->subDays(29)->startOfDay(),
            }))
            ->when(($filters['courier'] ?? null) !== null, fn (Builder $query) => $query->where('courier', $filters['courier']))
            ->when(($filters['payment'] ?? null) !== null, fn (Builder $query) => match ($filters['payment']) {
                // Transfers and payment links still to arrive.
                'awaiting' => $query->where('payment_type', '!=', PaymentType::Cod)->where('payment_status', PaymentStatus::Unpaid),
                'with_courier' => $query->where('payment_status', PaymentStatus::CodCollectedByCourier),
                default => $query->whereIn('payment_status', [PaymentStatus::Paid, PaymentStatus::CodReceived]),
            });
    }

    /** Payment states where the money is in the shop's hands: a delivered order in one of them is finished. */
    public const SETTLED = [PaymentStatus::Paid, PaymentStatus::CodReceived];

    /**
     * Narrows to one status tab. "active": open orders plus delivered ones whose money has not arrived yet;
     * "delivered": only those still waiting for money; "history": delivered and paid, nothing left to do; "all".
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public static function applyStatus(Builder $query, string $status): Builder
    {
        $unsettledDelivered = fn (Builder $query) => $query->where('status', OrderStatus::Delivered)->whereNotIn('payment_status', self::SETTLED);

        return match ($status) {
            'all' => $query,
            'active' => $query->where(fn (Builder $query) => $query->whereIn('status', OrderStatus::open())->orWhere($unsettledDelivered)),
            'delivered' => $query->where($unsettledDelivered),
            'history' => $query->where('status', OrderStatus::Delivered)->whereIn('payment_status', self::SETTLED),
            default => $query->where('status', $status),
        };
    }

    /**
     * Orders the list by one column, with the newest order breaking ties so paging stays stable.
     * Statuses sort along the order's path (new → delivered, then returned and cancelled), not alphabetically.
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public static function applySort(Builder $query, ?string $sort, ?string $direction): Builder
    {
        $direction = $direction === 'asc' ? 'asc' : 'desc';

        match ($sort) {
            'number' => $query->orderBy('number', $direction),
            'total' => $query->orderBy('total', $direction),
            'customer' => $query->orderBy(Customer::query()->select('name')->whereColumn('customers.id', 'orders.customer_id')->limit(1), $direction),
            'items' => $query->orderBy(OrderItem::query()->selectRaw('coalesce(sum(qty), 0)')->whereColumn('order_items.order_id', 'orders.id'), $direction),
            'status' => $query->orderByRaw(
                'case orders.status '.collect(OrderStatus::cases())->map(fn (OrderStatus $status, int $index): string => "when '{$status->value}' then {$index}")->implode(' ').' end '.$direction,
            ),
            default => $query->orderBy('created_at', $direction),
        };

        return $query->orderBy('id', 'desc');
    }
}
