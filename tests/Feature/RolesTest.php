<?php

use Inertia\Testing\AssertableInertia as Assert;

it('gives owners access to money, team and shop settings', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/money')->assertOk();
    $this->actingAs($owner)->get('/team')->assertOk();
    $this->actingAs($owner)->get('/settings/shop')->assertOk();
    $this->actingAs($owner)->get('/orders')->assertInertia(fn (Assert $page) => $page
        ->where('shop.role', 'owner')
        ->where('can.viewFinancials', true)
        ->where('can.manageTeam', true)
        ->where('can.manageShop', true));
});

it('never lets a page prop shadow the shared shop and role', function () {
    [$owner] = ownerWithShop();

    foreach (['/orders', '/orders/new', '/products', '/products/create', '/products/import', '/customers', '/customers/create', '/money', '/more', '/account', '/team', '/settings/shop'] as $path) {
        $this->actingAs($owner)->get($path)->assertInertia(fn (Assert $page) => $page->where('shop.role', 'owner'));
    }
});

it('keeps staff out of money, team and shop settings', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    $this->actingAs($staff)->get('/money')->assertForbidden();
    $this->actingAs($staff)->get('/team')->assertForbidden();
    $this->actingAs($staff)->get('/settings/shop')->assertForbidden();
    $this->actingAs($staff)->put('/settings/shop', ['name' => 'Renamed'])->assertForbidden();

    expect($shop->fresh()->name)->not->toBe('Renamed');
});

it('tells the UI to hide owner-only things from staff', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    $this->actingAs($staff)->get('/orders')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('shop.role', 'staff')
        ->where('can.viewFinancials', false)
        ->where('can.manageTeam', false)
        ->where('can.manageShop', false));
});

it('lets staff use the everyday screens', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    foreach (['/orders', '/orders/new', '/products', '/products/create', '/customers', '/customers/create', '/more', '/account'] as $path) {
        $this->actingAs($staff)->get($path)->assertOk();
    }
});

it('lets the owner update shop details with a normalized phone', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/shop', ['name' => 'Nino Boutique', 'phone' => '555 98 76 54', 'city' => 'თბილისი', 'address' => 'ვაჟა-ფშაველას 1'])
        ->assertSessionHasNoErrors();

    expect($shop->fresh())->name->toBe('Nino Boutique')->phone->toBe('+995555987654')->city->toBe('თბილისი');
});
