<?php

namespace App\Http\Controllers;

use App\Http\Requests\Marketing\UpdateMarketingAdvisorRequest;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/**
 * What the owner tells the marketing advisor: the goal, the monthly ad budget and a note. Owners only (it is money),
 * the same as the ad account.
 */
class MarketingAdvisorController extends Controller
{
    public function update(UpdateMarketingAdvisorRequest $request, CurrentShop $currentShop): RedirectResponse
    {
        $shop = $currentShop->get();
        $note = trim((string) $request->input('note'));
        $budget = $request->input('budget');

        $shop->update(['settings' => [...($shop->settings ?? []), 'marketing' => [
            'goal' => $request->input('goal'),
            'budget' => $budget !== null && $budget !== '' ? (int) $budget : null,
            'note' => $note !== '' ? $note : null,
        ]]]);

        Inertia::flash('success', __('Saved.'));

        return back();
    }
}
