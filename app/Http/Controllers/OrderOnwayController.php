<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Onway\OnwayApiException;
use App\Services\Onway\OnwayShipper;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Sending an order to the Onway.ge courier from the order page, and calling it back.
 */
class OrderOnwayController extends Controller
{
    public function send(Request $request, Order $order, OnwayShipper $onway): RedirectResponse
    {
        Gate::authorize('update', $order);

        // The weight comes from the products; when one has none the owner says what the parcel weighs.
        $order->loadMissing('items.variant.product');
        $weight = $request->input('weight');
        $request->merge(['weight' => is_string($weight) ? str_replace(',', '.', trim($weight)) : $weight]);
        $data = $request->validate(
            ['weight' => [Rule::requiredIf(OnwayShipper::parcelWeightFor($order) === null), 'nullable', 'numeric', 'min:0.01', 'max:1000']],
            ['weight.required' => __('Pick the parcel weight first.'), 'weight.numeric' => __('Enter the parcel weight in kg, like 1 or 0.5.'), 'weight.min' => __('The parcel must weigh more than 0 kg.'), 'weight.max' => __('The parcel can weigh at most 1000 kg.')],
        );

        try {
            $order = $onway->send($order, $request->user(), isset($data['weight']) ? (float) $data['weight'] : null);
        } catch (OnwayApiException $exception) {
            Log::warning('Onway order failed', ['shop' => $order->shop_id, 'order' => $order->id, 'error' => $exception->getMessage()]);
            Inertia::flash('error', __('Onway.ge did not take the order: :reason', ['reason' => $exception->getMessage()]));

            return back();
        }

        Inertia::flash('success', $order->status === OrderStatus::Sent
            ? __('Order #:number was sent with Onway.ge. Tracking number :tracking.', ['number' => $order->number, 'tracking' => $order->tracking_number])
            : __('Order #:number was registered with Onway.ge (tracking number :tracking). Mark it as with the courier when they pick it up.', ['number' => $order->number, 'tracking' => $order->tracking_number]));

        return back();
    }

    public function cancel(Request $request, Order $order, OnwayShipper $onway): RedirectResponse
    {
        Gate::authorize('update', $order);

        try {
            $onway->cancel($order, $request->user());
        } catch (OnwayApiException $exception) {
            Log::warning('Onway cancellation failed', ['shop' => $order->shop_id, 'order' => $order->id, 'error' => $exception->getMessage()]);
            Inertia::flash('error', __('Onway.ge did not cancel the delivery: :reason', ['reason' => $exception->getMessage()]));

            return back();
        }

        Inertia::flash('success', __('The Onway.ge delivery was cancelled.'));

        return back();
    }
}
