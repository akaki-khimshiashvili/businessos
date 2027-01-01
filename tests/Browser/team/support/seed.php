<?php

/**
 * Fills the throwaway database with one business of each type, each with an owner and staff, and a solo shop.
 * Argument: the password of every account. Prints the accounts as JSON after "@@".
 */

use App\Enums\BusinessType;
use App\Enums\ShopRole;
use App\Models\Shop;
use App\Models\User;
use App\Services\Auth\RegistrationService;
use App\Support\Tenancy\CurrentShop;
use Database\Seeders\CatalogSeeder;
use Illuminate\Support\Facades\Artisan;

$app = require __DIR__.'/bootstrap.php';
$password = $argv[1];

foreach (['demo:clinic', 'demo:appointments', 'demo:responder'] as $command) {
    if (Artisan::call($command, ['--password' => $password]) !== 0) {
        fwrite(STDERR, Artisan::output());
        exit(1);
    }
}

$person = fn (User $user): array => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email];

$register = function (string $email, string $name, string $shopName) use ($app, $password): Shop {
    ['user' => $user, 'shop' => $shop] = $app->make(RegistrationService::class)->registerOwner([
        'name' => $name,
        'email' => $email,
        'password' => $password,
        'shop_name' => $shopName,
        'business_type' => BusinessType::Shop->value,
        'locale' => 'ka',
    ]);
    $user->forceFill(['email_verified_at' => now()])->save();

    return $shop;
};

$staff = function (Shop $shop, string $email, string $name) use ($password): User {
    $user = User::factory()->create(['name' => $name, 'email' => $email, 'password' => $password, 'locale' => 'ka']);
    $shop->addMember($user, ShopRole::Staff);

    return $user;
};

$shop = $register('shop-owner@e2e.test', 'მაია მაღაზია', 'ტესტ ბუტიკი');
$app->make(CurrentShop::class)->runAs($shop, fn () => $app->make(CatalogSeeder::class)->setContainer($app)->__invoke(['shop' => $shop]));
$solo = $register('solo-owner@e2e.test', 'სოლო მფლობელი', 'სოლო მაღაზია');

$shopOf = fn (string $email): Shop => User::query()->where('email', $email)->firstOrFail()->shops()->oldest('shops.id')->firstOrFail();

$businesses = [
    'clinic' => $shopOf('clinic@businessos.test'),
    'shop' => $shop,
    'responder' => $shopOf('responder@businessos.test'),
    'appointments' => $shopOf('barber@businessos.test'),
    'solo' => $solo,
];

$result = [];

foreach ($businesses as $key => $business) {
    // People answer every chat here: the assistant stays off.
    $business->update(['settings' => [...($business->settings ?? []), 'ai_replies' => false]]);
    $owner = $business->members()->where('role', ShopRole::Owner)->with('user')->firstOrFail()->user;
    $result[$key] = ['shopId' => $business->id, 'owner' => $person($owner)];

    if ($key !== 'solo') {
        $result[$key]['staff'] = $person($staff($business, "{$key}-ana@e2e.test", 'ანა რეგისტრატურა'));
    }
}

$result['clinic']['staff2'] = $person($staff($businesses['clinic'], 'clinic-luka@e2e.test', 'ლუკა ოპერატორი'));
$result['clinic']['doctor'] = $person($businesses['clinic']->members()->where('role', ShopRole::Doctor)->with('user')->firstOrFail()->user);

User::query()->update(['locale' => 'ka']);

echo '@@'.json_encode($result, JSON_UNESCAPED_UNICODE);
