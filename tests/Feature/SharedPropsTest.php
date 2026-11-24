<?php

use App\Http\Middleware\HandleInertiaRequests;
use Inertia\Testing\AssertableInertia as Assert;

/*
| What travels with every page. The dictionary is most of it, so it is sent once and kept by the browser.
*/

it('sends the translations on the first visit only', function () {
    [$owner] = ownerWithShop(['locale' => 'ka']);

    $this->actingAs($owner)->get('/more')->assertInertia(fn (Assert $page) => $page->has('translations'));

    // The browser says which once-props it already has; the next pages leave them out.
    $this->actingAs($owner)
        ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()), 'X-Inertia-Except-Once-Props' => 'translations.ka'])
        ->get('/more')
        ->assertOk()
        ->assertJsonMissingPath('props.translations');
});

it('sends the other language’s translations after switching language', function () {
    [$owner] = ownerWithShop(['locale' => 'en']);

    $this->actingAs($owner)
        ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()), 'X-Inertia-Except-Once-Props' => 'translations.ka'])
        ->get('/more')
        ->assertOk()
        ->assertJsonPath('props.translations', fn ($translations) => is_array($translations));
});
