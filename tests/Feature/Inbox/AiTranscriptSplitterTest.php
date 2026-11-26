<?php

use Anthropic\Client;
use App\Services\Chat\AiTranscriptSplitter;
use App\Services\Chat\SimulatedChatAnalyzer;
use App\Services\Chat\TranscriptParser;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/*
| A chat copied straight from Instagram or Messenger has no "Name:" lines. Claude then says which lines make up each
| message and who wrote it; the text always comes from the paste. Claude's API is faked here.
*/

/**
 * Claude answers each split request with the given line ranges, in order. Returns the requests the app sent.
 *
 * @param  list<array<string, mixed>|Response>  $answers
 */
function claudeSplits(array $answers): ArrayObject
{
    $requests = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler(array_map(fn (array|Response $answer): Response => $answer instanceof Response ? $answer : new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_'.uniqid(),
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-haiku-5-5',
        'content' => [['type' => 'text', 'text' => json_encode($answer, JSON_UNESCAPED_UNICODE)]],
        'stop_reason' => 'end_turn',
        'stop_sequence' => null,
        'usage' => ['input_tokens' => 200, 'output_tokens' => 100],
    ])), $answers)));
    $stack->push(Middleware::history($requests));

    config(['services.anthropic.api_key' => 'test-key']);
    app()->instance(Client::class, new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]));

    return $requests;
}

const INSTAGRAM_COPY = <<<'TXT'
    mariam.lomidze
    გამარჯობა, ეს კაბა M ზომაში გაქვთ?
    12:04
    კი, გვაქვს, 119 ლარი
    ავიღებ
    Seen
    TXT;

it('splits a chat copied without names into messages using Claude', function () {
    [, $shop] = ownerWithShop();
    $shop->update(['name' => 'ნინოს ბუტიკი']);
    $requests = claudeSplits([[
        'buyer' => 'mariam.lomidze',
        'messages' => [
            ['from' => 'buyer', 'first' => 2, 'last' => 2, 'time' => '12:04'],
            ['from' => 'shop', 'first' => 4, 'last' => 4, 'time' => null],
            ['from' => 'buyer', 'first' => 5, 'last' => 5, 'time' => null],
        ],
    ]]);

    $analysis = inShop($shop, fn () => app(SimulatedChatAnalyzer::class)->analyze(INSTAGRAM_COPY));

    expect($analysis->messages)->toBe([
        ['author' => 'mariam.lomidze', 'fromShop' => false, 'text' => 'გამარჯობა, ეს კაბა M ზომაში გაქვთ?', 'time' => '12:04'],
        ['author' => 'ნინოს ბუტიკი', 'fromShop' => true, 'text' => 'კი, გვაქვს, 119 ლარი', 'time' => null],
        ['author' => 'mariam.lomidze', 'fromShop' => false, 'text' => 'ავიღებ', 'time' => null],
    ])
        ->and($requests)->toHaveCount(1);

    $sent = json_decode((string) $requests[0]['request']->getBody(), true);

    expect($sent['model'])->toBe('claude-haiku-5-5')
        ->and($sent['messages'][0]['content'])->toContain('4| კი, გვაქვს, 119 ლარი');
});

it('keeps the pasted text even when Claude returns ranges out of order or out of bounds', function () {
    claudeSplits([[
        'buyer' => null,
        'messages' => [
            ['from' => 'buyer', 'first' => 2, 'last' => 2, 'time' => null],
            ['from' => 'shop', 'first' => 1, 'last' => 1, 'time' => null],
            ['from' => 'shop', 'first' => 4, 'last' => 99, 'time' => 'soon'],
            ['from' => 'shop', 'first' => 4, 'last' => 4, 'time' => 'soon'],
        ],
    ]]);

    $messages = app(AiTranscriptSplitter::class)->split(INSTAGRAM_COPY);

    expect($messages)->toBe([
        ['author' => null, 'fromShop' => false, 'text' => 'გამარჯობა, ეს კაბა M ზომაში გაქვთ?', 'time' => null],
        ['author' => null, 'fromShop' => true, 'text' => 'კი, გვაქვს, 119 ლარი', 'time' => null],
    ]);
});

it('falls back to one message per line when Claude cannot answer', function () {
    claudeSplits([new Response(500, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"api_error","message":"down"}}')]);
    [, $shop] = ownerWithShop();

    $analysis = inShop($shop, fn () => app(SimulatedChatAnalyzer::class)->analyze("გამარჯობა\nკაბა რა ღირს?\n119 ლარი"));

    expect(array_column($analysis->messages, 'text'))->toBe(['გამარჯობა', 'კაბა რა ღირს?', '119 ლარი']);
});

it('does not ask Claude when every line names who wrote it', function () {
    $requests = claudeSplits([]);
    [, $shop] = ownerWithShop();

    $analysis = inShop($shop, fn () => app(SimulatedChatAnalyzer::class)->analyze("ნინო: გამარჯობა\nმე: გამარჯობა!"));

    expect($requests)->toHaveCount(0)
        ->and(array_column($analysis->messages, 'fromShop'))->toBe([false, true]);
});

it('does not ask Claude without an API key', function () {
    config(['services.anthropic.api_key' => null]);
    app()->instance(Client::class, Mockery::mock(Client::class)->shouldNotReceive('messages')->getMock());
    [, $shop] = ownerWithShop();

    $analysis = inShop($shop, fn () => app(SimulatedChatAnalyzer::class)->analyze("გამარჯობა\nკაბა რა ღირს?"));

    expect($analysis->messages)->toHaveCount(2);
});

it('reads chats copied from WhatsApp Web', function () {
    $messages = app(TranscriptParser::class)->parse(<<<'TXT'
        [14:02, 26/11/2026] Nino: გამარჯობა
        [14:03, 26/11/2026] მე: გამარჯობა!
        TXT);

    expect($messages)->toBe([
        ['author' => 'Nino', 'fromShop' => false, 'text' => 'გამარჯობა', 'time' => '14:02'],
        ['author' => 'მე', 'fromShop' => true, 'text' => 'გამარჯობა!', 'time' => '14:03'],
    ]);
});
