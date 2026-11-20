<?php

namespace App\Http\Controllers;

use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Screens of the app shell. Orders, products and money get their real content in later milestones.
 */
class AppPagesController extends Controller
{
    public function home(): RedirectResponse
    {
        return redirect()->route('orders.index');
    }

    public function orders(): Response
    {
        return Inertia::render('Orders/Index');
    }

    public function newOrder(): Response
    {
        return Inertia::render('Orders/Create');
    }

    public function products(): Response
    {
        return Inertia::render('Products/Index');
    }

    public function money(CurrentShop $currentShop): Response
    {
        Gate::authorize('viewFinancials', $currentShop->get());

        return Inertia::render('Money/Index');
    }

    public function more(): Response
    {
        return Inertia::render('More/Index');
    }

    public function account(): Response
    {
        return Inertia::render('Settings/Account');
    }

    public function noShop(Request $request, CurrentShop $currentShop): Response|RedirectResponse
    {
        if ($currentShop->check()) {
            return redirect()->route('orders.index');
        }

        return Inertia::render('NoShop', ['email' => $request->user()?->email]);
    }
}
