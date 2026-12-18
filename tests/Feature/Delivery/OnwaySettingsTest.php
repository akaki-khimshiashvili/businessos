<?php

use App\Models\OnwayAccount;
use App\Models\Shop;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The shop's Onway.ge courier account: saving it, keeping the key secret, testing it and disconnecting.
*/

/**
 * @return array<string, mixed>
 */
function onwayForm(array $overrides = []): array
{
    return [
        'username' => 'nino-shop',
        'api_key' => 'secret-key-123',
        'pickup_name' => 'Nino Beridze',
        'pickup_phone' => '+995599123456',
        'pickup_city_id' => 1,
        'pickup_address' => 'რუსთაველის 12',
        'pickup_company' => '',
        ...$overrides,
    ];
}

function onwayOf(Shop $shop): ?OnwayAccount
{
    return inShop($shop, fn () => OnwayAccount::query()->first());
}

it('saves the account encrypted and never sends the key to the page', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/delivery', onwayForm())->assertSessionHasNoErrors();

    $account = onwayOf($shop);
    expect($account->api_key)->toBe('secret-key-123')
        ->and($account->connected_by)->toBe($owner->id)
        ->and(DB::table('onway_accounts')->value('api_key'))->not->toContain('secret-key-123');

    $this->get('/settings/delivery')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Delivery')
            ->where('account.hasKey', true)
            ->where('account.pickupCity', 'თბილისი')->where('account.pickupCityId', 1)->has('cities', 1598)
            ->missing('account.api_key')
            ->missing('account.apiKey'));

    expect($this->get('/settings/delivery')->getContent())->not->toContain('secret-key-123');
});

it('keeps the saved key when it is left blank', function () {
    [$owner, $shop] = ownerWithShop();
    $this->actingAs($owner)->put('/settings/delivery', onwayForm())->assertSessionHasNoErrors();

    $this->put('/settings/delivery', onwayForm(['api_key' => '', 'pickup_city_id' => 2]))->assertSessionHasNoErrors();

    $account = onwayOf($shop);
    expect($account->api_key)->toBe('secret-key-123')->and($account->pickup_city)->toBe('ბათუმი')->and($account->pickup_city_id)->toBe(2);
});

it('needs a key the first time', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/delivery', onwayForm(['api_key' => '']))->assertSessionHasErrors('api_key');
});

it('is for the owner only', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    $this->actingAs($staff)->get('/settings/delivery')->assertForbidden();
    $this->put('/settings/delivery', onwayForm())->assertForbidden();
    $this->post('/settings/delivery/test')->assertForbidden();
    $this->delete('/settings/delivery')->assertForbidden();
    expect(onwayOf($shop))->toBeNull();
});

it('is not there for a clinic', function () {
    [$owner] = bookingClinic();

    $this->actingAs($owner)->get('/settings/delivery')->assertNotFound();
});

it('tests the connection with the saved login', function () {
    Http::fake(['onway.ge/*' => Http::response(['cod' => 1])]);
    [$owner, $shop] = ownerWithShop();
    $this->actingAs($owner)->put('/settings/delivery', onwayForm());

    $this->post('/settings/delivery/test')->assertSessionHas('inertia.flash_data.success');

    Http::assertSent(fn ($request) => $request->url() === 'https://onway.ge/index.php?route=api/order/getusercod'
        && $request['username'] === 'nino-shop'
        && $request['key'] === 'secret-key-123');
    expect(onwayOf($shop)->status)->toBe(OnwayAccount::STATUS_ACTIVE);
});

it('shows why the connection test failed', function () {
    Http::fake(['onway.ge/*' => Http::response(['error' => 'Invalid key'], 200)]);
    [$owner, $shop] = ownerWithShop();
    $this->actingAs($owner)->put('/settings/delivery', onwayForm());

    $this->post('/settings/delivery/test')->assertSessionHas('inertia.flash_data.error');

    $account = onwayOf($shop);
    expect($account->status)->toBe(OnwayAccount::STATUS_ERROR)->and($account->last_error)->toBe('Invalid key');
});

it('treats a server error as a failed test', function () {
    Http::fake(['onway.ge/*' => Http::response('boom', 500)]);
    [$owner, $shop] = ownerWithShop();
    $this->actingAs($owner)->put('/settings/delivery', onwayForm());

    $this->post('/settings/delivery/test')->assertSessionHas('inertia.flash_data.error');

    expect(onwayOf($shop)->status)->toBe(OnwayAccount::STATUS_ERROR);
});

it('disconnects', function () {
    [$owner, $shop] = ownerWithShop();
    $this->actingAs($owner)->put('/settings/delivery', onwayForm());

    $this->delete('/settings/delivery')->assertRedirect();

    expect(onwayOf($shop))->toBeNull();
});

it('keeps no usual parcel weight', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/delivery', onwayForm(['default_weight' => '5']))->assertSessionHasNoErrors();

    expect(Schema::hasColumn('onway_accounts', 'default_weight'))->toBeFalse()
        ->and(onwayOf($shop)->getAttributes())->not->toHaveKey('default_weight');

    $this->get('/settings/delivery')->assertInertia(fn (Assert $page) => $page->missing('account.defaultWeight'));
});

it('opens the delivery page before anything is connected', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/settings/delivery')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Settings/Delivery')->where('account', null));
});

it('saves the pickup phone as a 9-digit number and refuses anything else', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/delivery', onwayForm(['pickup_phone' => '+995 599 12 34 56']))->assertSessionHasNoErrors();
    expect(onwayOf($shop)->pickup_phone)->toBe('599123456');

    $this->put('/settings/delivery', onwayForm(['pickup_phone' => '12345']))->assertSessionHasErrors('pickup_phone');
    $this->put('/settings/delivery', onwayForm(['pickup_phone' => '+4915112345678']))->assertSessionHasErrors('pickup_phone');
});

it('needs a pickup city from Onway’s list', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/delivery', onwayForm(['pickup_city_id' => '']))->assertSessionHasErrors('pickup_city_id');
    $this->put('/settings/delivery', onwayForm(['pickup_city_id' => 999999]))->assertSessionHasErrors('pickup_city_id');
});

it('prefills the pickup address from the shop and the owner', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['name' => 'Nino Shop', 'phone' => '+995599123456', 'address' => 'რუსთაველის 12', 'city' => 'თბილისი']);

    $this->actingAs($owner)->get('/settings/delivery')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Delivery')
            ->where('prefill.name', $owner->name)
            ->where('prefill.company', 'Nino Shop')
            ->where('prefill.phone', '599123456')
            ->where('prefill.address', 'რუსთაველის 12')
            ->where('prefill.cityId', 1));
});

it('saves and tests the connection in one step', function () {
    [$owner, $shop] = ownerWithShop();
    Http::fake(['onway.ge/*' => Http::response(['cod' => 1])]);

    $this->actingAs($owner)->put('/settings/delivery', onwayForm(['test' => true]))->assertSessionHasNoErrors();

    $account = onwayOf($shop);
    expect($account->status)->toBe(OnwayAccount::STATUS_ACTIVE)->and($account->last_error)->toBeNull();
    Http::assertSent(fn ($request) => str_contains($request->url(), 'api/order/getusercod'));
});

it('keeps the saved login and shows the reason when the save and test fails', function () {
    [$owner, $shop] = ownerWithShop();
    Http::fake(['onway.ge/*' => Http::response(['error' => 'Invalid key'], 200)]);

    $this->actingAs($owner)->put('/settings/delivery', onwayForm(['test' => true]))->assertSessionHasNoErrors();

    $account = onwayOf($shop);
    expect($account)->not->toBeNull()
        ->and($account->status)->toBe(OnwayAccount::STATUS_ERROR)
        ->and($account->last_error)->not->toBeNull();
});
