<?php

use Inertia\Testing\AssertableInertia as Assert;

/*
| The setup guide: how to connect Instagram and Facebook, step by step.
*/

it('shows the setup guide to the owner, who can go straight to connecting', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/guide')->assertInertia(fn (Assert $page) => $page
        ->component('Guide/Index')
        ->where('canConnect', true));
});

it('shows the guide to staff too, who pass it on to the owner', function () {
    [, $shop] = ownerWithShop();

    $this->actingAs(staffOf($shop))->get('/guide')->assertInertia(fn (Assert $page) => $page
        ->component('Guide/Index')
        ->where('canConnect', false));
});

it('keeps the guide behind sign-in', function () {
    $this->get('/guide')->assertRedirect();
});
