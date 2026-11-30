<?php

namespace App\Http\Controllers;

use App\Enums\PaymentType;
use App\Enums\ShopType;
use App\Http\Requests\Settings\ConfirmPasswordRequest;
use App\Http\Requests\Settings\UpdateShopRequest;
use App\Services\Account\ShopData;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Catalog\ShopTypeDetector;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ShopSettingsController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private ShopTypeDetector $shopType) {}

    public function edit(): Response
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);
        // Shops from before detection existed catch up here, so the page always shows the current result.
        $this->shopType->refresh($shop);

        // Not called "shop": that key is the shared current-shop prop (with the role) and must not be shadowed.
        return Inertia::render('Settings/Shop', [
            'details' => [
                ...$shop->only(['name', 'address', 'city']),
                'phone' => $shop->phone !== null ? substr((string) PhoneNormalizer::format($shop->phone), 5) : null,
                'paymentDetails' => $shop->settings['payment_details'] ?? null,
                'paymentMethods' => array_map(fn (PaymentType $type): string => $type->value, $shop->paymentMethods()),
                'paymentLink' => $shop->paymentLink(),
                'deliveryFee' => isset($shop->settings['delivery_fee']) ? Money::toInput((int) $shop->settings['delivery_fee']) : null,
                // null = detected automatically; otherwise the type the owner picked.
                'type' => $shop->hasManualType() ? $shop->type()->value : null,
                // What the products point to right now (null: no products yet, or a mixed catalog).
                'detectedType' => $this->shopType->detect($shop)?->value,
                'optionFirst' => $shop->settings['option_labels'][0] ?? null,
                'optionSecond' => $shop->settings['option_labels'][1] ?? null,
                'acceptsReturns' => $shop->acceptsReturns(),
                'returnPolicy' => $shop->returnPolicy(),
                'morningSummary' => $shop->wantsMorningSummary(),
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

        if ($request->wantsAutomaticType()) {
            $this->shopType->refresh($shop);
        }

        Inertia::flash('success', __('Saved.'));

        return back();
    }

    /**
     * Everything the shop keeps in the app, as one JSON file (the right to data portability).
     */
    public function export(ShopData $data): StreamedResponse
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        $name = Str::slug($shop->name) ?: 'shop';

        return response()->streamDownload(
            fn () => print (json_encode($data->export($shop), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            "{$name}-data-".now()->format('Y-m-d').'.json',
            ['Content-Type' => 'application/json'],
        );
    }

    /**
     * Deletes the shop and everything in it, at once. Confirmed with the owner's password; cannot be undone.
     */
    public function destroy(ConfirmPasswordRequest $request, ShopData $data): RedirectResponse
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        $data->erase($shop);
        $request->session()->forget('current_shop_id');

        Inertia::flash('success', __('The shop and all its data were deleted.'));

        return redirect()->route('home');
    }
}
