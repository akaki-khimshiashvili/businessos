<?php

use App\Enums\Theme;
use Inertia\Testing\AssertableInertia as Assert;

it('defaults to Georgian', function () {
    config(['app.locale' => 'ka']);

    $this->get('/login')->assertInertia(fn (Assert $page) => $page
        ->where('app.locale', 'ka')
        ->where('translations.Log in', 'შესვლა'));
});

it('saves language and theme on the account', function () {
    [$owner] = ownerWithShop(['locale' => 'ka']);

    $this->actingAs($owner)->patch('/preferences', ['locale' => 'en', 'theme' => 'dark'])->assertRedirect();

    $owner->refresh();
    expect($owner->locale)->toBe('en')->and($owner->theme)->toBe(Theme::Dark);
    $this->actingAs($owner)->get('/orders')->assertInertia(fn (Assert $page) => $page->where('app.locale', 'en')->where('auth.user.theme', 'dark'));
});

it('lets guests switch language on the login screen', function () {
    config(['app.locale' => 'ka']);

    $this->patch('/preferences', ['locale' => 'en'])->assertRedirect();

    $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('app.locale', 'en'));
});

it('rejects unknown languages and themes', function () {
    $this->patch('/preferences', ['locale' => 'fr', 'theme' => 'neon'])->assertSessionHasErrors(['locale', 'theme']);
});

it('shows validation messages in Georgian', function () {
    config(['app.locale' => 'ka']);

    $this->post('/login', [])->assertSessionHasErrors(['identifier' => 'შეავსეთ ელფოსტა ან ტელეფონი.']);
});
