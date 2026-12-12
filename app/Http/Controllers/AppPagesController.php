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
    /** The help center's sections; their questions are in resources/js/lib/help/sections. */
    public const HELP_SECTIONS = ['getting-started', 'accounts', 'chats', 'orders', 'products', 'customers', 'website', 'marketing', 'money', 'plan', 'team-account'];

    public function home(CurrentShop $currentShop): RedirectResponse
    {
        return redirect()->route($currentShop->homeRoute());
    }

    public function more(): Response
    {
        return Inertia::render('More/Index');
    }

    /**
     * Step-by-step setup: connecting Instagram and Facebook, with what to press on every screen.
     */
    public function guide(Request $request, CurrentShop $currentShop): Response
    {
        return Inertia::render('Guide/Index', [
            // Only someone who manages the shop can connect accounts; others read the guide and pass it on.
            'canConnect' => $request->user()?->can('update', $currentShop->get()) ?? false,
        ]);
    }

    public function help(): Response
    {
        return Inertia::render('Help/Index');
    }

    public function helpSection(string $section): Response
    {
        return Inertia::render('Help/Section', ['slug' => $section]);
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
