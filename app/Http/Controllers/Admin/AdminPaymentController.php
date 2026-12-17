<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Billing\ChargeKind;
use App\Enums\Billing\ChargeStatus;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every Flitt payment across all shops, newest first.
 */
class AdminPaymentController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(ChargeStatus::class)],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $payments = Payment::query()
            ->with('shop:id,name')
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['q'] ?? null, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
                ->where('order_id', 'ilike', "%{$term}%")
                ->orWhereHas('shop', fn (Builder $query) => $query->where('name', 'ilike', "%{$term}%"))))
            ->latest()
            ->paginate(30)
            ->withQueryString()
            ->through(fn (Payment $payment): array => self::row($payment));

        return Inertia::render('Admin/Payments', [
            'payments' => $payments,
            'filters' => ['status' => $filters['status'] ?? null, 'q' => $filters['q'] ?? null],
            'totals' => [
                'approved' => self::sumByCurrency(Payment::query()->where('status', ChargeStatus::Approved)->whereNotNull('paid_at')),
                'approvedCount' => Payment::query()->where('status', ChargeStatus::Approved)->whereNotNull('paid_at')->count(),
                'failedCount' => Payment::query()->whereIn('status', [ChargeStatus::Declined, ChargeStatus::Expired])->where('kind', '!=', ChargeKind::Card)->count(),
            ],
        ]);
    }

    /**
     * Payment amounts added up per currency: a lari amount and a dollar amount are never added together.
     *
     * @param  Builder<Payment>  $query
     * @return array<string, int>
     */
    public static function sumByCurrency(Builder $query): array
    {
        return $query->selectRaw('currency, sum(amount) as total')->groupBy('currency')->pluck('total', 'currency')
            ->map(fn (mixed $total): int => (int) $total)->all();
    }

    /**
     * One payment as the admin lists show it.
     *
     * @return array<string, mixed>
     */
    public static function row(Payment $payment): array
    {
        return [
            'id' => $payment->id,
            'orderId' => $payment->order_id,
            'shop' => $payment->shop === null ? null : ['id' => $payment->shop->id, 'name' => $payment->shop->name],
            'kind' => $payment->kind->value,
            'plan' => $payment->plan?->label(),
            'period' => $payment->period,
            'aiReplies' => $payment->ai_replies,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'status' => $payment->status->value,
            'card' => $payment->card_mask,
            'failureReason' => $payment->failure_reason,
            'createdAt' => $payment->created_at->format('j M Y, H:i'),
        ];
    }
}
