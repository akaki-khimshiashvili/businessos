<?php

use App\Models\AiUsage;
use App\Services\Assistant\AiUsageMeter;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Runs one fake Claude call through the meter and returns the response the caller gets.
 *
 * @param  array<string, mixed>  $body
 */
function meteredCall(array $body, int $status = 200, string $path = '/v1/messages'): Response
{
    $response = new Response($status, ['Content-Type' => 'application/json'], json_encode($body));

    /** @var Response $result */
    $result = app(AiUsageMeter::class)->handle(new Request('POST', 'https://api.anthropic.com'.$path), fn (RequestInterface $request): Response => $response);

    return $result;
}

/**
 * @return array<string, mixed>
 */
function claudeAnswer(string $model = 'claude-haiku-5-5'): array
{
    return [
        'model' => $model,
        'content' => [['type' => 'text', 'text' => '{}']],
        'usage' => ['input_tokens' => 1200, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 8000, 'output_tokens' => 400],
    ];
}

it('records the tokens and cost of a Claude call, with the shop and the chat', function () {
    [, $shop] = ownerWithShop();

    $response = inShop($shop, fn () => app(AiUsageMeter::class)->forConversation(42, fn () => meteredCall(claudeAnswer())));

    $usage = AiUsage::query()->sole();

    // 1200 × $0.10 + 8000 × $0.01 + 400 × $0.50 per million tokens = 120 + 80 + 200 millionths of a dollar.
    expect($usage->shop_id)->toBe($shop->id)
        ->and($usage->chat_conversation_id)->toBe(42)
        ->and($usage->model)->toBe('claude-haiku-5-5')
        ->and($usage->input_tokens)->toBe(1200)
        ->and($usage->cache_read_tokens)->toBe(8000)
        ->and($usage->output_tokens)->toBe(400)
        ->and($usage->cost_micro_usd)->toBe(400)
        // The caller still reads the whole answer.
        ->and(json_decode((string) $response->getBody(), true)['model'])->toBe('claude-haiku-5-5');
});

it('prices cache writes and the stronger models', function () {
    expect(AiUsageMeter::cost('claude-haiku-5-5', 0, 8000, 0, 0))->toBe(1000)
        ->and(AiUsageMeter::cost('claude-opus-5-5', 10_000, 0, 0, 3000))->toBe(100_000)
        ->and(AiUsageMeter::cost('some-unknown-model', 1000, 0, 0, 1000))->toBe(0);
});

it('does not record failed calls or token counting', function () {
    meteredCall(['type' => 'error'], status: 529);
    meteredCall(['input_tokens' => 100], path: '/v1/messages/count_tokens');

    expect(AiUsage::query()->count())->toBe(0);
});

it('reports the cost by feature, per chat and per plan', function () {
    AiUsage::factory()->create(['chat_conversation_id' => 1, 'cost_micro_usd' => 1000]);
    AiUsage::factory()->create(['chat_conversation_id' => 1, 'cost_micro_usd' => 1000]);
    AiUsage::factory()->create(['chat_conversation_id' => 2, 'cost_micro_usd' => 4000]);
    AiUsage::factory()->create(['source' => 'ShopAdvisor', 'model' => 'claude-opus-5-5', 'cost_micro_usd' => 90_000]);

    $this->artisan('ai:usage')
        ->expectsOutputToContain('Total: $0.0960')
        ->expectsOutputToContain('Buyer chats: 2, 1.5 Claude calls each. Cost per chat: average $0.0030')
        ->expectsOutputToContain('Cost per AI reply: average $0.0020.')
        ->assertSuccessful();
});

it('says when nothing was recorded', function () {
    $this->artisan('ai:usage')->expectsOutputToContain('No Claude calls recorded')->assertSuccessful();
});
