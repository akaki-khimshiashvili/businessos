<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Services\Orders\OrderConfirmationMessage;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStatusService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Quick changes from the order page and the board: move the status, mark the payment, add a tracking number.
 */
class OrderStatusController extends Controller
{
    public function update(Request $request, Order $order, OrderStatusService $statuses, OrderConfirmationMessage $confirmation): RedirectResponse
    {
        Gate::authorize('update', $order);

        $data = $request->validate([
            'status' => ['required', Rule::enum(OrderStatus::class)],
            'tracking_number' => ['nullable', 'string', 'max:64'],
        ]);

        $wasNew = $order->status === OrderStatus::New;
        $order = $statuses->transition($order, OrderStatus::from($data['status']), $request->user(), $data['tracking_number'] ?? null);
        $told = $wasNew && $order->status === OrderStatus::Confirmed ? $confirmation->send($order) : null;

        Inertia::flash('success', $told === true
            ? __('Order #:number confirmed. The buyer got the details in their chat.', ['number' => $order->number])
            : __('Order #:number: :status.', ['number' => $order->number, 'status' => __($order->status->label())]));

        if ($told === false) {
            Inertia::flash('error', __('The buyer could not be messaged automatically. Please tell them yourself.'));
        }

        return back();
    }

    public function payment(Request $request, Order $order, OrderService $orders): RedirectResponse
    {
        Gate::authorize('update', $order);

        $data = $request->validate(['payment_status' => ['required', Rule::enum(PaymentStatus::class)]]);
        $order = $orders->setPayment($order, PaymentStatus::from($data['payment_status']), $request->user());

        Inertia::flash('success', __('Payment: :status.', ['status' => __($order->payment_status->label())]));

        return back();
    }

    public function tracking(Request $request, Order $order, OrderService $orders): RedirectResponse
    {
        Gate::authorize('update', $order);

        $data = $request->validate(['tracking_number' => ['nullable', 'string', 'max:64']]);
        $orders->setTracking($order, $data['tracking_number'] ?? null, $request->user());

        Inertia::flash('success', __('Saved.'));

        return back();
    }
}
