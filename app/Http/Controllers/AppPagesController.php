<?php

namespace App\Http\Controllers;

use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Screens of the app shell. Orders get their real content in a later milestone.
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
