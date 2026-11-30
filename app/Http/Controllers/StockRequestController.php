<?php

namespace App\Http\Controllers;

use App\Models\StockRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * A buyer waiting for a sold-out size: the team wrote to them (or they no longer want it), so they leave the list.
 */
class StockRequestController extends Controller
{
    public function destroy(StockRequest $stockRequest): RedirectResponse
    {
        Gate::authorize('update', $stockRequest->product()->firstOrFail());

        $stockRequest->delete();

        return back();
    }
}
