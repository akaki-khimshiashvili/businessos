<?php

namespace App\Http\Controllers;

use App\Models\OnwayAccount;
use App\Rules\NoMarkup;
use App\Services\Onway\OnwayApiException;
use App\Services\Onway\OnwayCities;
use App\Services\Onway\OnwayClient;
use App\Services\Onway\OnwayShipper;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The shop's Onway.ge courier account: the API login and where Onway collects the parcels. Owner only.
 * The API key is never sent to the browser: the page only knows whether one is saved.
 */
class OnwaySettingsController extends Controller
{
    public function __construct(private CurrentShop $currentShop) {}

    public function edit(Request $request): Response
    {
        $this->authorizeOwner();

        $account = OnwayAccount::query()->first();

        return Inertia::render('Settings/Delivery', [
            // Onway's own destinations, for picking the pickup city.
            'cities' => OnwayCities::all(),
            // What a new account starts from: the shop's own details, so setting it up is mostly checking them.
            'prefill' => $this->prefill($request),
            'account' => $account === null ? null : [
                'username' => $account->username,
                'hasKey' => filled($account->api_key),
                'pickupName' => $account->pickup_name,
                'pickupPhone' => $account->pickup_phone,
                'pickupCity' => $account->pickup_city,
                'pickupCityId' => $account->pickup_city_id,
                'pickupAddress' => $account->pickup_address,
                'pickupCompany' => $account->pickup_company,
                'status' => $account->status,
                'lastError' => $account->last_error,
                'invoiceEnabled' => $account->invoice_enabled,
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->authorizeOwner();

        $account = OnwayAccount::query()->first();

        $data = $request->validate([
            'username' => ['required', 'string', 'max:120'],
            'api_key' => [$account === null ? 'required' : 'nullable', 'string', 'max:255'],
            'pickup_name' => ['required', 'string', new NoMarkup, 'max:120'],
            'pickup_phone' => ['required', 'string', 'max:32', function (string $attribute, mixed $value, \Closure $fail): void {
                if (OnwayShipper::onwayPhone((string) $value) === null) {
                    $fail(__('Onway.ge needs a 9-digit mobile number.'));
                }
            }],
            'pickup_city_id' => ['required', 'integer', function (string $attribute, mixed $value, \Closure $fail): void {
                if (OnwayCities::find((int) $value) === null) {
                    $fail(__('Pick the pickup city from Onway’s list.'));
                }
            }],
            'pickup_address' => ['required', 'string', new NoMarkup, 'max:255'],
            'pickup_company' => ['nullable', 'string', new NoMarkup, 'max:160'],
        ]);

        $fields = [
            'username' => trim($data['username']),
            'pickup_name' => trim($data['pickup_name']),
            'pickup_phone' => (string) OnwayShipper::onwayPhone($data['pickup_phone']),
            'pickup_city_id' => (int) $data['pickup_city_id'],
            'pickup_city' => mb_substr((string) OnwayCities::find((int) $data['pickup_city_id'])['name'], 0, 80),
            'pickup_address' => trim($data['pickup_address']),
            'pickup_company' => filled($data['pickup_company'] ?? null) ? trim($data['pickup_company']) : null,
        ];

        if (filled($data['api_key'] ?? null)) {
            $fields['api_key'] = trim($data['api_key']);
        }

        // New credentials get a fresh start: the old error no longer applies.
        if ($account === null || isset($fields['api_key']) || $account->username !== $fields['username']) {
            $fields += ['status' => OnwayAccount::STATUS_ACTIVE, 'last_error' => null];
        }

        if ($account === null) {
            OnwayAccount::query()->create([...$fields, 'connected_by' => $request->user()?->id]);
        } else {
            $account->update($fields);
        }

        // "Save and test connection": the saved login is checked straight away.
        if ($request->boolean('test')) {
            return $this->runConnectionTest(OnwayAccount::query()->firstOrFail());
        }

        Inertia::flash('success', __('Saved.'));

        return back();
    }

    /**
     * The shop's details as the pickup address of a new account: the sender's name and 9-digit phone, the address, and the
     * city when it clearly is one of Onway's.
     *
     * @return array{name: string, phone: string, address: string, city: string, cityId: int|null}
     */
    private function prefill(Request $request): array
    {
        $shop = $this->currentShop->get();

        return [
            'name' => (string) ($request->user()?->name ?? $shop?->name),
            'company' => (string) $shop?->name,
            'phone' => (string) OnwayShipper::onwayPhone($shop?->phone),
            'address' => (string) $shop?->address,
            'city' => (string) $shop?->city,
            'cityId' => OnwayCities::matchByName((string) $shop?->city)['id'] ?? null,
        ];
    }

    /**
     * Asks Onway whether the saved login works.
     */
    public function test(): RedirectResponse
    {
        $this->authorizeOwner();

        $account = OnwayAccount::query()->first();

        if ($account === null) {
            Inertia::flash('error', __('Save your Onway.ge login first.'));

            return back();
        }

        return $this->runConnectionTest($account);
    }

    /**
     * Checks the saved login with Onway and keeps the result on the account (shown on the page).
     */
    private function runConnectionTest(OnwayAccount $account): RedirectResponse
    {
        try {
            OnwayClient::for($account)->testConnection();
        } catch (OnwayApiException $exception) {
            Log::warning('Onway connection test failed', ['shop' => $account->shop_id, 'error' => $exception->getMessage()]);
            $account->update(['status' => OnwayAccount::STATUS_ERROR, 'last_error' => mb_strimwidth($exception->getMessage(), 0, 250, '…')]);
            Inertia::flash('error', __('Onway.ge did not accept the login: :reason', ['reason' => $exception->getMessage()]));

            return back();
        }

        // Asked once here: cash on delivery orders need invoice billing, so the courier fee goes to the shop and not the buyer.
        $account->update(['status' => OnwayAccount::STATUS_ACTIVE, 'last_error' => null, 'invoice_enabled' => OnwayClient::for($account)->invoiceEnabled()]);
        Inertia::flash('success', __('Connected to Onway.ge.'));

        return back();
    }

    public function destroy(): RedirectResponse
    {
        $this->authorizeOwner();

        OnwayAccount::query()->delete();
        Inertia::flash('success', __('Onway.ge disconnected.'));

        return back();
    }

    private function authorizeOwner(): void
    {
        Gate::authorize('update', $this->currentShop->get() ?? abort(404));
    }
}
