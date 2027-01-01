<?php

use Anthropic\Client;
use App\Http\Controllers\AppPagesController;
/*
| The help center: a list of sections, a page for each, and its questions in resources/js/lib/help.
*/

use App\Models\Shop;
use App\Services\Help\HelpAiSearch;
use App\Services\Help\HelpArticles;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Support\Facades\RateLimiter;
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

/**
 * Claude's next answer to the help search. Returns the requests sent to it.
 *
 * @param  list<int>  $numbers
 */
function claudePicks(array $numbers): ArrayObject
{
    $requests = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler([new GuzzleResponse(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_help',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-haiku-5-5',
        'content' => [['type' => 'text', 'text' => json_encode(['numbers' => $numbers])]],
        'stop_reason' => 'end_turn',
        'stop_sequence' => null,
        'usage' => ['input_tokens' => 1800, 'output_tokens' => 12],
    ]))]));
    $stack->push(Middleware::history($requests));

    config(['services.anthropic.api_key' => 'test-key']);
    app()->instance(Client::class, new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]));

    return $requests;
}

it('reads every help question for the AI search', function () {
    $ids = 0;

    foreach (AppPagesController::HELP_SECTIONS as $section) {
        $ids += preg_match_all("/^            id: '/m", file_get_contents(resource_path("js/lib/help/sections/{$section}.ts")));
    }

    expect(app(HelpAiSearch::class)->questions())->toHaveCount($ids)->not->toBeEmpty();
});

it('asks the cheap model once per search and returns only questions that exist', function () {
    [$owner] = ownerWithShop();
    $keys = array_keys(app(HelpAiSearch::class)->questions());
    $requests = claudePicks([2, 9999, 1]);

    foreach (['ფოტო არ იტვირთება', '  ფოტო  არ იტვირთება '] as $query) {
        $this->actingAs($owner)->postJson('/help/search', ['q' => $query])->assertOk()->assertExactJson(['matches' => [$keys[1], $keys[0]]]);
    }

    $sent = json_decode((string) $requests[0]['request']->getBody(), true);

    expect($requests)->toHaveCount(1)
        ->and($sent['model'])->toBe('claude-haiku-5-5')
        ->and($sent['thinking'])->toBe(['type' => 'disabled'])
        ->and($sent['max_tokens'])->toBe(300);
});

it('stops asking the AI after the shop’s daily limit', function () {
    [$owner, $shop] = ownerWithShop();
    $requests = claudePicks([1]);

    foreach (range(1, HelpAiSearch::DAILY_CALLS) as $call) {
        RateLimiter::hit("help-ai-search:{$shop->id}", 86400);
    }

    $this->actingAs($owner)->postJson('/help/search', ['q' => 'stock is wrong'])->assertExactJson(['matches' => null]);
    expect($requests)->toHaveCount(0);
});

it('offers no AI search without an API key', function () {
    [$owner] = ownerWithShop();
    config(['services.anthropic.api_key' => null]);

    $this->actingAs($owner)->get('/help')->assertInertia(fn (Assert $page) => $page->where('aiSearch', false));
    $this->actingAs($owner)->postJson('/help/search', ['q' => 'stock is wrong'])->assertExactJson(['matches' => null]);
});

it('tells only clinics about the history of services', function () {
    $read = fn (string $type): string => app(HelpArticles::class)->text('en', true, false, shop: Shop::factory()->clinic()->create(['business_type' => $type]));

    expect($read('clinic'))->toContain('had done before?')
        ->and($read('appointments'))->not->toContain('had done before?');
});
