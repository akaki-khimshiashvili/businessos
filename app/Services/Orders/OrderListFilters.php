<?php

namespace App\Services\Orders;

use App\Enums\Courier;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

/**
 * The filters of the order list, shared by the list screen and its Excel export so both show the same orders.
 */
class OrderListFilters
{
    public const PERIODS = ['today', 'week', 'month'];

    public const PAYMENT_FILTERS = ['awaiting', 'with_courier', 'settled'];

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'status' => ['nullable', Rule::in(['active', 'all', ...OrderStatus::values()])],
            'period' => ['nullable', Rule::in(self::PERIODS)],
            'courier' => ['nullable', Rule::enum(Courier::class)],
            'payment' => ['nullable', Rule::in(self::PAYMENT_FILTERS)],
            'q' => ['nullable', 'string', 'max:100'],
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

    /**
     * Narrows to one status tab: "active" (open orders), "all", or a single status.
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public static function applyStatus(Builder $query, string $status): Builder
    {
        return $query
            ->when($status === 'active', fn (Builder $query) => $query->whereIn('status', OrderStatus::open()))
            ->when(! in_array($status, ['active', 'all'], true), fn (Builder $query) => $query->where('status', $status));
    }
}
