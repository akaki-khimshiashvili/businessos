<?php

namespace App\Http\Controllers;

use App\Services\Account\SetupGuide;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "First steps": the setup guide a new owner lands on after signing up. It can be hidden and opened again from More.
 */
class SetupGuideController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private SetupGuide $guide) {}

    public function show(): Response
    {
        $shop = $this->currentShop->get() ?? abort(404);
        Gate::authorize('update', $shop);

        return Inertia::render('Start/Index', [
            'steps' => $this->guide->steps($shop),
            'hidden' => $this->guide->isHidden($shop),
            'shopName' => $shop->name,
        ]);
    }

    /**
     * "Hide the guide": the card on the orders page goes away; More keeps a way back.
     */
    public function hide(): RedirectResponse
    {
        $shop = $this->currentShop->get() ?? abort(404);
        Gate::authorize('update', $shop);

        $this->guide->hide($shop);

        return redirect()->route($this->currentShop->homeRoute());
    }

    /**
     * "Show the first steps again" (More): brings the guide back and opens it.
     */
    public function restart(): RedirectResponse
    {
        $shop = $this->currentShop->get() ?? abort(404);
        Gate::authorize('update', $shop);

        $this->guide->show($shop);

        return redirect()->route('start');
    }
}
