<?php

/*
| The assistant inside the app: it answers from the help center, looks up only what the person may see, and only offers
| a support request.
*/

use Anthropic\Client;
use App\Http\Controllers\AppPagesController;
use App\Models\HelpChat;
use App\Models\Order;
use App\Models\SupportRequest;
use App\Services\Help\HelpArticles;
use App\Services\Help\ShopLookup;
use App\Support\Tenancy\CurrentShop;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as GuzzleResponse;

/**
 * Claude's next answers, one per call. Returns the requests sent to it.
 *
 * @param  list<array{0: list<array<string, mixed>>, 1: string}>  $answers  Content blocks and stop reason
 */
function appAssistantAnswers(array $answers): ArrayObject
{
    $requests = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler(array_map(fn (array $answer): GuzzleResponse => new GuzzleResponse(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_app',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-haiku-5-5',
        'content' => $answer[0],
        'stop_reason' => $answer[1],
        'stop_sequence' => null,
        'usage' => ['input_tokens' => 1000, 'output_tokens' => 50],
    ])), $answers)));
    $stack->push(Middleware::history($requests));

    config(['services.anthropic.api_key' => 'test-key']);
    app()->instance(Client::class, new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]));

    return $requests;
}

function assistantQuestion(string $text): array
{
    return ['message' => $text, 'page' => '/orders'];
}

it('answers with what it looked up and offers a support request without sending it', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id, 'number' => 7]));

    $requests = appAssistantAnswers([
        [[
            ['type' => 'tool_use', 'id' => 'tu_1', 'name' => 'find_orders', 'input' => ['search' => '#7']],
            ['type' => 'tool_use', 'id' => 'tu_2', 'name' => 'offer_support_request', 'input' => ['category' => 'bug', 'subject' => 'Courier', 'message' => 'The courier status does not change.']],
        ], 'tool_use'],
        [[['type' => 'text', 'text' => 'Order #7 is here.']], 'end_turn'],
    ]);

    $this->actingAs($owner)->postJson('/help/assistant', assistantQuestion('where is order 7?'))
        ->assertOk()
        ->assertJson(['reply' => 'Order #7 is here.', 'support' => ['category' => 'bug', 'subject' => 'Courier']]);

    $second = json_decode((string) $requests[1]['request']->getBody(), true);
    $found = json_decode($second['messages'][2]['content'][0]['content'], true);

    expect($found['orders'][0]['number'])->toBe(7)
        ->and($second['system'][0]['cache_control'])->toBe(['type' => 'ephemeral'])
        ->and(inShop($shop, fn () => SupportRequest::query()->count()))->toBe(0);
});

it('never reaches another shop', function () {
    [, $shop] = ownerWithShop();
    [, $other] = ownerWithShop();
    inShop($other, fn () => Order::factory()->create(['shop_id' => $other->id, 'number' => 7]));

    $found = inShop($shop, function () use ($shop): array {
        $owner = $shop->members()->first();
        app(CurrentShop::class)->set($shop, $owner);

        return json_decode(app(ShopLookup::class)->run('find_orders', ['search' => '#7']), true);
    });

    expect($found['found'])->toBe(0);
});

it('offers and runs only what the staff member may open', function () {
    [, $shop] = ownerWithShop();
    $staff = staffWith($shop, ['orders' => false, 'money' => false]);

    inShop($shop, function () use ($shop, $staff): void {
        app(CurrentShop::class)->set($shop, $staff->memberships()->first());
        $lookup = app(ShopLookup::class);

        expect(array_column($lookup->tools(), 'name'))->toBe(['shop_status', 'find_products', 'find_customers'])
            ->and($lookup->run('money_summary', ['period' => 'month']))->toContain('no access')
            ->and($lookup->run('find_orders', []))->toContain('no access')
            ->and($lookup->run('shop_status', []))->not->toContain('connected_accounts');
    });
});

it('stops asking once the shop used up the day', function () {
    [$owner] = ownerWithShop();
    config(['businessos.help.assistant_daily_limit' => 1]);
    $requests = appAssistantAnswers([[[['type' => 'text', 'text' => 'Hello.']], 'end_turn']]);

    $this->actingAs($owner)->postJson('/help/assistant', assistantQuestion('hi'))->assertJson(['reply' => 'Hello.']);
    $this->actingAs($owner)->postJson('/help/assistant', assistantQuestion('again'))->assertOk();

    expect($requests)->toHaveCount(1);
});

it('keeps it behind sign-in and refuses an empty question', function () {
    $this->postJson('/help/assistant', assistantQuestion('hi'))->assertUnauthorized();

    [$owner] = ownerWithShop();

    $this->actingAs($owner)->postJson('/help/assistant', ['message' => ''])->assertUnprocessable();
});

it('reads every help article in both languages', function () {
    $articles = app(HelpArticles::class);
    $english = $articles->text('en', false, false);
    $georgian = $articles->text('ka', false, false);
    $total = 0;

    foreach (AppPagesController::HELP_SECTIONS as $section) {
        if (! in_array($section, ['clinic', 'responder'], true)) {
            $total += preg_match_all('/\bid: \'/', file_get_contents(resource_path("js/lib/help/sections/{$section}.ts")));
        }
    }

    expect(substr_count($english, '## '))->toBe($total)
        ->and(substr_count($georgian, '## '))->toBe($total)
        ->and($english)->not->toContain('{')
        ->and($articles->text('en', true, true))->not->toBe('');
});

it('saves the chat and continues it with what was said before', function () {
    [$owner, $shop] = ownerWithShop();
    $requests = appAssistantAnswers([[[['type' => 'text', 'text' => 'First.']], 'end_turn'], [[['type' => 'text', 'text' => 'Second.']], 'end_turn']]);

    $chat = $this->actingAs($owner)->postJson('/help/assistant', assistantQuestion('one'))->json('chat');
    $this->postJson('/help/assistant', ['chat' => $chat, ...assistantQuestion('two')])->assertJson(['chat' => $chat, 'reply' => 'Second.']);

    expect(json_decode((string) $requests[1]['request']->getBody(), true)['messages'])->toHaveCount(3);

    $this->getJson('/help/assistant')->assertJsonPath('chats.0.title', 'one')->assertJsonCount(1, 'chats');
    $this->getJson("/help/assistant/{$chat}")->assertJsonCount(4, 'messages');
    $this->deleteJson("/help/assistant/{$chat}")->assertOk();

    expect(inShop($shop, fn () => HelpChat::query()->count()))->toBe(0);
});

it('keeps each person’s chats to themselves', function () {
    [$owner, $shop] = ownerWithShop();
    [$stranger] = ownerWithShop();
    $staff = staffOf($shop);
    $chat = inShop($shop, fn () => HelpChat::factory()->create(['shop_id' => $shop->id, 'user_id' => $owner->id]));
    config(['services.anthropic.api_key' => 'test-key']);

    foreach ([$staff, $stranger] as $other) {
        $this->actingAs($other)->getJson('/help/assistant')->assertJsonCount(0, 'chats');
        $this->getJson("/help/assistant/{$chat->id}")->assertNotFound();
        $this->postJson('/help/assistant', ['chat' => $chat->id, ...assistantQuestion('hi')])->assertNotFound();
        $this->deleteJson("/help/assistant/{$chat->id}")->assertNotFound();
    }
});
