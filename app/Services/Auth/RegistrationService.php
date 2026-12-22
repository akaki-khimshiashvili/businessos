<?php

namespace App\Services\Auth;

use App\Enums\AppointmentKind;
use App\Enums\AuthEventType;
use App\Enums\BusinessType;
use App\Enums\Currency;
use App\Enums\ShopRole;
use App\Models\Shop;
use App\Models\User;
use App\Support\Countries;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RegistrationService
{
    public function __construct(private AuthEventLogger $events) {}

    /**
     * Creates the owner account, their shop and the owner membership in one transaction.
     *
     * @param  array{name: string, email: string, phone?: string|null, password: string, shop_name: string, locale: string, country?: string, currency?: string|null, business_type?: string|null}  $data
     * @return array{user: User, shop: Shop}
     */
    public function registerOwner(array $data): array
    {
        [$user, $shop] = DB::transaction(function () use ($data): array {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'password' => $data['password'],
                'locale' => $data['locale'],
                'terms_accepted_at' => now(),
                'terms_version' => (string) config('businessos.legal.version'),
            ]);

            // One free trial per phone number (when one is given): a number that already has a shop starts without one.
            $phone = $data['phone'] ?? null;
            $hadShop = $phone !== null && Shop::query()->where('phone', $phone)->exists();

            $country = strtoupper($data['country'] ?? Countries::GEORGIA);
            $country = Countries::exists($country) ? $country : Countries::GEORGIA;
            $currency = Currency::tryFrom((string) ($data['currency'] ?? ''));

            if ($country === Countries::GEORGIA) {
                $currency = Currency::Gel;
            } elseif ($currency === null || ! in_array($currency, Currency::forCountry($country), true)) {
                $currency = Countries::defaultCurrency($country);
            }

            $businessType = BusinessType::tryFrom((string) ($data['business_type'] ?? '')) ?? BusinessType::Shop;

            $shop = Shop::create([
                'name' => $data['shop_name'],
                'business_type' => $businessType,
                'settings' => $businessType === BusinessType::Appointments
                    ? ['appointment_kind' => (AppointmentKind::tryFrom((string) ($data['appointment_kind'] ?? '')) ?? AppointmentKind::Other)->value]
                    : null,
                'phone' => $phone,
                'country' => $country,
                'currency' => $currency->value,
                'timezone' => Countries::defaultTimezone($country),
            ]);

            $shop->startTrial(eligible: ! $hadShop);
            $shop->addMember($user, ShopRole::Owner);

            return [$user, $shop];
        });

        $this->events->log(AuthEventType::Registered, $user, $user->email, [], $shop->id);
        Log::info('New shop registered', ['shop_id' => $shop->id, 'shop' => $shop->name]);

        return ['user' => $user, 'shop' => $shop];
    }
}
