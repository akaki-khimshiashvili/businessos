<?php

/*
| The help center: a list of sections, a page for each, and its questions in resources/js/lib/help.
*/

use App\Http\Controllers\AppPagesController;
use Inertia\Testing\AssertableInertia as Assert;

it('shows the help center and each section to everyone in the shop', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    $this->actingAs($staff)->get('/help')->assertInertia(fn (Assert $page) => $page->component('Help/Index'));

    foreach (AppPagesController::HELP_SECTIONS as $section) {
        $this->actingAs($staff)->get("/help/{$section}")->assertInertia(fn (Assert $page) => $page
            ->component('Help/Section')
            ->where('slug', $section));
    }

    $this->actingAs($staff)->get('/help/nothing')->assertNotFound();
});

it('keeps the help center behind sign-in', function () {
    $this->get('/help')->assertRedirect();
});

it('has content for every section, naming only buttons and pages that exist in the app', function () {
    $labels = json_decode(file_get_contents(lang_path('ka.json')), true);

    foreach (AppPagesController::HELP_SECTIONS as $section) {
        $content = file_get_contents(resource_path("js/lib/help/sections/{$section}.ts"));

        expect($content)->toContain("slug: '{$section}'");

        preg_match_all('/\{([A-Z0-9][^{}\'\n]*)\}/', $content, $named);
        preg_match_all("/link: \{ route: '([^']+)', label: '([^']+)'/", $content, $links);

        expect(array_values(array_diff([...$named[1], ...$links[2]], array_keys($labels))))->toBe([], "{$section} names something the app does not have");

        foreach ($links[1] as $route) {
            expect(Route::has($route))->toBeTrue("{$section} links to a missing page: {$route}");
        }
    }
});
