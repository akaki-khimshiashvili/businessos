<?php

namespace App\Services\Auth;

use App\Enums\AuthEventType;
use App\Enums\ShopRole;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RegistrationService
{
    public function __construct(private AuthEventLogger $events) {}

    /**
     * Creates the owner account, their shop and the owner membership in one transaction.
     *
     * @param  array{name: string, email: string, phone: string, password: string, shop_name: string, locale: string}  $data
     * @return array{user: User, shop: Shop}
     */
    public function registerOwner(array $data): array
    {
        [$user, $shop] = DB::transaction(function () use ($data): array {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'],
                'password' => $data['password'],
                'locale' => $data['locale'],
                'terms_accepted_at' => now(),
                'terms_version' => (string) config('businessos.legal.version'),
            ]);

            // One free trial per phone number: a number that already has a shop starts without one.
            $hadShop = Shop::query()->where('phone', $data['phone'])->exists();

            $shop = Shop::create([
                'name' => $data['shop_name'],
                'phone' => $data['phone'],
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
