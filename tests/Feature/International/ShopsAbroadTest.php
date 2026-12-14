<?php

use App\Enums\Billing\ChargeKind;
use App\Enums\Billing\SubscriptionStatus;
use App\Enums\Currency;
use App\Enums\Plan;
use App\Models\Payment;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Billing\FlittClient;
use App\Services\Billing\SubscriptionBilling;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/*
| Shops outside Georgia: sign-up with a country, phones of that country, prices and charges in dollars or euros.
*/

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function abroadRegistration(array $overrides = []): array
{
    return [
        'name' => 'Jane Miller',
        'shop_name' => 'Miller Goods',
        'email' => 'jane@example.com',
        'country' => 'US',
        'currency' => 'USD',
        'phone' => '(212) 555-0123',
        'password' => 'Tbilisi-Shop-2026',
        'password_confirmation' => 'Tbilisi-Shop-2026',
        'terms' => '1',
        ...$overrides,
    ];
}

it('creates a shop in the chosen country with its currency, time zone and phone', function () {
    Mail::fake();

    $this->post('/register', abroadRegistration(['country' => 'DE', 'currency' => 'EUR', 'phone' => '0151 2345 6789']))
        ->assertSessionHasNoErrors()->assertRedirect();

    $shop = Shop::query()->where('name', 'Miller Goods')->sole()->refresh();

    expect($shop->country)->toBe('DE')
        ->and($shop->currency)->toBe('EUR')
        ->and($shop->timezone)->toBe('Europe/Berlin')
        ->and($shop->phone)->toBe('+4915123456789')
        ->and(User::query()->where('email', 'jane@example.com')->sole()->phone)->toBe('+4915123456789');
});

it('uses the dollar for a country when no currency is sent, and always lari for Georgia', function () {
    Mail::fake();

    $this->post('/register', abroadRegistration(['currency' => null]))->assertSessionHasNoErrors();
    expect(Shop::query()->where('name', 'Miller Goods')->sole()->refresh()->currency)->toBe('USD');

    $this->post('/logout');
    $this->post('/register', abroadRegistration(['email' => 'nino@example.com', 'shop_name' => 'Nino', 'country' => 'GE', 'currency' => 'USD', 'phone' => '555 12 34 56']))->assertSessionHasNoErrors();
    expect(Shop::query()->where('name', 'Nino')->sole()->refresh()->currency)->toBe('GEL');
});

it('rejects an unknown country, a lari shop abroad and a number that is not a phone number', function () {
    $this->post('/register', abroadRegistration(['country' => 'XX']))->assertSessionHasErrors('country');
    $this->post('/register', abroadRegistration(['currency' => 'GEL']))->assertSessionHasErrors('currency');
    $this->post('/register', abroadRegistration(['phone' => '12345']))->assertSessionHasErrors('phone');
    $this->post('/register', abroadRegistration(['country' => '']))->assertSessionHasErrors('country');
});

it('lists the countries on the sign-up page', function () {
    $this->get('/register')->assertInertia(fn ($page) => $page->has('countries', 44)->where('countries.0.code', 'GE'));
});

it('prices the plans in each currency', function () {
    expect(Plan::Start->monthlyPrice(Currency::Gel))->toBe(19900)
        ->and(Plan::Start->monthlyPrice(Currency::Usd))->toBe(7500)
        ->and(Plan::Business->monthlyPrice(Currency::Eur))->toBe(10900)
        ->and(Plan::Pro->yearlyPrice(Currency::Usd))->toBe(199000)
        ->and(Plan::Pro->regularPrice(Currency::Usd))->toBe(29000);

    config(['businessos.plans.start.price' => 12900]);
    expect(Plan::Start->monthlyPrice(Currency::Gel))->toBe(12900)->and(Plan::Start->monthlyPrice(Currency::Usd))->toBe(0);
});

it('shows the plans page in the shop currency', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['currency' => 'EUR']);

    $this->actingAs($owner)->get('/settings/plan')->assertOk()->assertInertia(fn ($page) => $page
        ->where('currency', 'EUR')
        ->where('plans.0.monthly', 6900)
        ->where('customFrom', 19900)
        ->where('topUp.price', 900));
});

it('opens checkout in dollars for a dollar shop and keeps the subscription in them', function () {
    config(['services.flitt.merchant_id' => '1549901', 'services.flitt.secret_key' => 'test', 'app.url' => 'https://example.test']);
    Http::fake(['pay.flitt.com/api/checkout/url' => Http::response(['response' => ['response_status' => 'success', 'checkout_url' => 'https://pay.flitt.com/x', 'payment_id' => '1']])]);
    [$owner, $shop] = ownerWithShop();
    $shop->update(['country' => 'US', 'currency' => 'USD']);

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'business', 'period' => 'monthly'], ['X-Inertia' => 'true'])->assertStatus(409);

    $payment = Payment::query()->sole();
    expect($payment->currency)->toBe('USD')->and($payment->amount)->toBe(11900);
    Http::assertSent(fn (Request $request): bool => $request['request']['currency'] === 'USD' && $request['request']['amount'] === 11900);

    $fields = ['order_id' => $payment->order_id, 'merchant_id' => 1549901, 'order_status' => 'approved', 'response_status' => 'success', 'amount' => '11900', 'currency' => 'USD', 'payment_id' => 1, 'rectoken' => 'tok'];
    $this->postJson('/webhooks/flitt', [...$fields, 'signature' => app(FlittClient::class)->sign($fields)])->assertOk();

    expect(Subscription::query()->sole()->currency)->toBe('USD');
});

it('renews in the currency of the subscription', function () {
    config(['services.flitt.merchant_id' => '1549901', 'services.flitt.secret_key' => 'test', 'app.url' => 'https://example.test']);
    Http::fake(fn (Request $request) => Http::response(['response' => ['order_id' => $request['request']['order_id'], 'order_status' => 'declined', 'response_status' => 'success', 'amount' => (string) $request['request']['amount'], 'currency' => $request['request']['currency']]]));
    [, $shop] = ownerWithShop();
    $shop->update(['country' => 'DE', 'currency' => 'EUR']);
    $subscription = Subscription::factory()->for($shop)->create(['currency' => 'EUR', 'plan' => Plan::Business, 'period' => 'monthly', 'status' => SubscriptionStatus::Active, 'current_period_ends_at' => now()->addHours(10)]);

    $this->artisan('billing:renew')->assertSuccessful();

    $payment = Payment::query()->where('kind', ChargeKind::Renewal)->sole();
    expect($payment->currency)->toBe('EUR')->and($payment->amount)->toBe(10900)
        ->and(SubscriptionBilling::currencyFor($shop->refresh()))->toBe(Currency::Eur);
});

it('rejects the Trackings.ge courier for a shop outside Georgia', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['country' => 'US', 'currency' => 'USD']);
    $payload = ['customer' => ['name' => 'Jane', 'phone' => '212 555 0123'], 'channel' => 'instagram', 'items' => [['variant_id' => null, 'name' => 'Mug', 'qty' => 1, 'unit_price' => '30']], 'payment_type' => 'cod'];

    $this->actingAs($owner)->post('/orders', [...$payload, 'courier' => 'trackings'])->assertSessionHasErrors('courier');
    $this->actingAs($owner)->post('/orders', [...$payload, 'courier' => 'other'])->assertSessionHasNoErrors();
});

it('lets the owner change country, currency and time zone', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'country' => 'GB', 'currency' => 'EUR', 'timezone' => 'Europe/London'])
        ->assertSessionHasNoErrors();

    $shop->refresh();
    expect($shop->country)->toBe('GB')->and($shop->currency)->toBe('EUR')->and($shop->timezone)->toBe('Europe/London');

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'country' => 'GB', 'currency' => 'GEL'])->assertSessionHasErrors('currency');
    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'country' => 'GB', 'timezone' => 'Asia/Tbilisi'])->assertSessionHasErrors('timezone');
});

it('keeps the shop settings page owner-only', function () {
    [, $shop] = ownerWithShop();

    $this->actingAs(staffOf($shop))->put('/settings/shop', ['name' => 'X', 'country' => 'US', 'currency' => 'USD'])->assertForbidden();
});

it('reads phone numbers in the country of the current shop', function () {
    [, $shop] = ownerWithShop();
    $shop->update(['country' => 'US']);
    app(CurrentShop::class)->set($shop->refresh());

    expect(PhoneNormalizer::normalizeMobile('212 555 0123'))->toBe('+12125550123');
});
