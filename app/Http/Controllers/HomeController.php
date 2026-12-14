<?php

namespace App\Http\Controllers;

use App\Services\Account\SetupGuide;
use App\Services\Reports\HomeOverview;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The first screen of a shop's owner. Everyone else is sent on to where their own work starts.
 */
class HomeController extends Controller
{
    public function __invoke(CurrentShop $currentShop, HomeOverview $overview, SetupGuide $guide): Response|RedirectResponse
    {
        if ($currentShop->homeRoute() !== 'home') {
            return redirect()->route($currentShop->homeRoute());
        }

        $shop = $currentShop->get();

        return Inertia::render('Home/Index', [
            'overview' => fn (): array => $overview->for($shop),
            'setup' => fn (): ?array => $guide->progress($shop),
        ]);
    }
}
