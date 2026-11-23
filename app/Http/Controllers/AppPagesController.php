<?php

namespace App\Http\Controllers;

use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Simple screens of the app shell.
 */
class AppPagesController extends Controller
{
    public function home(): RedirectResponse
    {
        return redirect()->route('orders.index');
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
