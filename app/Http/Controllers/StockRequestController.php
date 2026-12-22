<?php

namespace App\Http\Controllers;

use App\Models\ChatConversation;
use App\Models\StockRequest;
use App\Services\Catalog\StockRequests;
use App\Services\Channels\MetaApiException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * A buyer waiting for a sold-out size: the team messages them that it is back, or takes them off the list (written to
 * elsewhere, or no longer interested).
 */
class StockRequestController extends Controller
{
    /**
     * Sends the ready "it is back, would you like to order it?" message into the buyer's chat.
     */
    public function tell(Request $request, StockRequest $stockRequest, StockRequests $stockRequests): RedirectResponse
    {
        Gate::authorize('update', $stockRequest->product()->firstOrFail());
        // It writes into the buyer's chat.
        Gate::authorize('viewAny', ChatConversation::class);

        if ($stockRequest->told_at !== null) {
            return back();
        }

        if ($stockRequest->restocked_at === null || $stockRequest->variant->stock_qty <= 0) {
            Inertia::flash('error', __('It is still sold out.'));

            return back();
        }

        try {
            $stockRequests->tellByPerson($stockRequest, $request->user());
        } catch (MetaApiException $exception) {
            Inertia::flash('error', $exception->getMessage());

            return back();
        }

        Inertia::flash('success', __('Message sent.'));

        return back();
    }

    public function destroy(StockRequest $stockRequest): RedirectResponse
    {
        Gate::authorize('update', $stockRequest->product()->firstOrFail());

        $stockRequest->delete();

        return back();
    }
}
