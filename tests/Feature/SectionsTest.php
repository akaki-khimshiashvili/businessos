<?php

use Inertia\Testing\AssertableInertia as Assert;

it('keeps every customer page in Customers: the list, analytics and who waits for a restock', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get(route('customers.index'))->assertOk();
    $this->actingAs($owner)->get('/customers/analytics')->assertInertia(fn (Assert $page) => $page->component('Customers/Analytics'));
    $this->actingAs($owner)->get('/customers/waiting')->assertInertia(fn (Assert $page) => $page->component('Customers/Waiting'));
});

it('opens product analytics under Products and ads under Marketing', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/products/analytics')->assertInertia(fn (Assert $page) => $page->component('Products/Analytics'));
    $this->actingAs($owner)->get('/marketing/ads')->assertInertia(fn (Assert $page) => $page->component('Marketing/Ads'));
    $this->actingAs($owner)->get('/marketing')->assertRedirect(route('posts.index'));
});

it('sends old links to where the pages live now', function (string $old, string $new) {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get($old)->assertRedirect($new);
})->with([
    'insights' => ['/insights', '/products/analytics'],
    'product insights' => ['/insights/products?days=90', '/products/analytics?days=90'],
    'customer insights' => ['/insights/customers', '/customers/analytics'],
    'ads' => ['/insights/ads?days=7', '/marketing/ads?days=7'],
    'waiting list' => ['/products/waiting?show=back', '/customers/waiting?show=back'],
]);
