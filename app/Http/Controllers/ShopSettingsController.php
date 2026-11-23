<?php

namespace App\Http\Controllers;

use App\Enums\ShopType;
use App\Http\Requests\Settings\UpdateShopRequest;
use App\Services\Auth\PhoneNormalizer;
use App\Support\Money;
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
                'paymentDetails' => $shop->settings['payment_details'] ?? null,
                'deliveryFee' => isset($shop->settings['delivery_fee']) ? Money::toInput((int) $shop->settings['delivery_fee']) : null,
                'type' => $shop->hasChosenType() ? $shop->type()->value : null,
                'optionFirst' => $shop->settings['option_labels'][0] ?? null,
                'optionSecond' => $shop->settings['option_labels'][1] ?? null,
            ],
            // Each type's own names for the two options, shown as placeholders when the owner leaves them blank.
            'presets' => collect(ShopType::cases())->mapWithKeys(fn (ShopType $type): array => [
                $type->value => array_map(fn (string $label): string => __($label), $type->optionLabels()),
            ])->all(),
        ]);
    }

    public function update(UpdateShopRequest $request): RedirectResponse
    {
        $shop = $this->currentShop->get();

        $shop->update([
            ...$request->shopAttributes(),
            'settings' => [...($shop->settings ?? []), ...$request->settings()],
        ]);

        Inertia::flash('success', __('Saved.'));

        return back();
    }
}
