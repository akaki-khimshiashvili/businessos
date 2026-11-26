<?php

namespace App\Http\Controllers;

use App\Services\Billing\FlittClient;
use App\Services\Billing\SubscriptionBilling;
use App\Services\Health\Alerter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Flitt's two ways of telling us how a payment went. Both are outside the web group (no session, no CSRF) and trust
 * only fields Flitt signed.
 *
 * - callback: server to server (JSON), retried by Flitt until it gets a 200.
 * - return: the owner's browser comes back from the checkout page (a form POST from Flitt's site, so the session cookie
 *   is not sent); we apply the result and redirect to the plan page with a GET, where the cookie works again.
 */
class FlittController extends Controller
{
    public function __construct(private FlittClient $flitt, private SubscriptionBilling $billing) {}

    public function callback(Request $request): Response
    {
        $allowed = (array) config('services.flitt.callback_ips');

        if ($allowed !== [] && ! in_array($request->ip(), $allowed, true)) {
            return response('Forbidden', 403);
        }

        $fields = $request->json()->all() ?: $request->all();

        if (! $this->flitt->hasValidSignature($fields)) {
            app(Alerter::class)->raise('billing.flitt_signature', 'critical', 'A payment callback arrived with an invalid signature',
                'Either FLITT_SECRET_KEY is wrong (then real payments are not being applied) or someone is sending fake payment results.',
                ['order_id' => $fields['order_id'] ?? null, 'ip' => $request->ip()]);

            return response('Invalid signature', 403);
        }

        $this->billing->applyResult($fields);

        return response('OK', 200);
    }

    public function return(Request $request): RedirectResponse
    {
        $fields = $request->all();
        $orderId = is_string($fields['order_id'] ?? null) ? $fields['order_id'] : null;

        if ($orderId !== null && $this->flitt->hasValidSignature($fields)) {
            $this->billing->applyResult($fields);
        }

        return redirect()->route('settings.plan', array_filter(['payment' => $orderId]));
    }
}
