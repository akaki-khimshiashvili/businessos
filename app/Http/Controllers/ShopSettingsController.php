<?php

namespace App\Http\Controllers;

use App\Http\Requests\Settings\UpdateShopRequest;
use App\Services\Auth\PhoneNormalizer;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ShopSettingsController extends Controller
{
    public function __construct(private CurrentShop $currentShop) {}

    public function edit(): Response
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        // Not called "shop": that key is the shared current-shop prop (with the role) and must not be shadowed.
        return Inertia::render('Settings/Shop', [
            'details' => [
                ...$shop->only(['name', 'address', 'city']),
                'phone' => $shop->phone !== null ? substr((string) PhoneNormalizer::format($shop->phone), 5) : null,
            ],
        ]);
    }

    public function update(UpdateShopRequest $request): RedirectResponse
    {
        $this->currentShop->get()->update($request->validated());

        Inertia::flash('success', __('Saved.'));

        return back();
    }
}
