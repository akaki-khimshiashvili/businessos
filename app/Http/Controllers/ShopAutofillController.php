<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileImport\SaveWebsiteRequest;
use App\Models\ProfileDraft;
use App\Services\Profile\FetchAllowance;
use App\Services\Profile\ShopAutofill;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * "Fill this in for me" on Shop details: the AI reads the shop's Instagram, Facebook and website into a draft. The page
 * puts the draft into its empty fields; only the page's own Save stores anything.
 */
class ShopAutofillController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private ShopAutofill $autofill, private FetchAllowance $allowance) {}

    /**
     * Starts reading. A website address sent along is saved first; without one the saved address stays.
     */
    public function start(SaveWebsiteRequest $request): RedirectResponse
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        $url = $request->websiteAddress();

        if ($url !== null) {
            $shop->update(['settings' => [...($shop->settings ?? []), 'website_url' => $url]]);
        }

        if (! $this->autofill->hasAccount() && $shop->websiteUrl() === null) {
            Inertia::flash('error', __('Connect Instagram or Facebook, or enter your website, first.'));

            return redirect()->route('settings.shop');
        }

        $refusal = $this->allowance->start($shop);

        if ($refusal !== null) {
            Inertia::flash('error', $refusal);
        }

        return redirect()->route('settings.shop');
    }

    /**
     * Puts the draft away: the owner discarded it, or saved the page with it filled in.
     */
    public function dismiss(): RedirectResponse
    {
        Gate::authorize('update', $this->currentShop->get());

        ProfileDraft::current()?->update(['status' => ProfileDraft::DISMISSED]);

        return redirect()->route('settings.shop');
    }
}
