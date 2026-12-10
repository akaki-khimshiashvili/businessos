<?php

use Anthropic\Client;
use App\Jobs\RefreshShopAdvice;
use App\Jobs\TranslateShopAdvice;
use App\Models\Shop;
use App\Models\ShopAdvice;
use App\Services\Ads\AdviceTranslator;
use App\Services\Ads\ShopAdvisor;
use App\Support\Tenancy\CurrentShop;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Claude answers these JSONs in turn; returns the requests it was sent.
 *
 * @param  array<string, mixed>  ...$answers
 */
function claudeAnswersInTurn(array ...$answers): ArrayObject
{
    $requests = new ArrayObject;
    $responses = array_map(fn (array $answer): Response => new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
        'content' => [['type' => 'text', 'text' => json_encode($answer, JSON_UNESCAPED_UNICODE)]],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 900, 'output_tokens' => 300],
    ], JSON_UNESCAPED_UNICODE)), $answers);
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($requests));
    config(['services.anthropic.api_key' => 'test-key']);
    app()->instance(Client::class, new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]));

    return $requests;
}

function georgianAdvice(Shop $shop): ShopAdvice
{
    return inShop($shop, fn () => ShopAdvice::query()->create([
        'shop_id' => $shop->id,
        'summary' => 'თვე კარგი იყო.',
        'items' => [['kind' => 'content', 'title' => 'გადაიღეთ რილსი', 'detail' => 'რილსებმა იმუშავა.', 'steps' => ['ორშაბათს გადაიღეთ.'], 'impact' => null, 'productId' => null]],
        'report' => [
            'worked' => [['title' => 'რილსები მუშაობს', 'evidence' => '12 შეკვეთა.']],
            'notWorking' => [],
            'campaigns' => [['name' => 'შაბათის რეკლამა', 'goal' => 'messages', 'productIds' => [], 'audience' => 'თბილისი', 'placements' => 'Instagram Reels', 'dailyBudget' => 10, 'days' => 5, 'creative' => 'ვიდეო', 'caption' => 'მოგვწერეთ', 'offer' => null, 'measure' => '5 დღეში']],
            'contentPlan' => [['day' => 'ორშაბათი', 'time' => '21:00', 'format' => 'reel', 'idea' => 'აჩვენეთ კაბა.', 'productId' => null]],
        ],
        'source' => 'ai',
        'locale' => 'ka',
        'generated_at' => now(),
    ]));
}

/**
 * @return array<string, mixed>
 */
function englishTexts(array $overrides = []): array
{
    return [
        'summary' => 'The month went well.',
        'actions' => [['title' => 'Film a reel', 'detail' => 'Reels worked.', 'steps' => ['Film it on Monday.'], 'impact' => '']],
        'worked' => [['title' => 'Reels work', 'evidence' => '12 orders.']],
        'notWorking' => [],
        'campaigns' => [['name' => 'Saturday ad', 'audience' => 'Tbilisi', 'placements' => 'Instagram Reels', 'creative' => 'A video', 'caption' => 'Write to us', 'offer' => '', 'measure' => 'In 5 days']],
        'contentPlan' => [['day' => 'Monday', 'idea' => 'Show the dress.']],
        ...$overrides,
    ];
}

it('translates the advice with the small model, keeps everything but the words, and shows it in each language', function () {
    [$owner, $shop] = ownerWithShop(['locale' => 'en']);
    $advice = georgianAdvice($shop);
    $requests = claudeAnswersInTurn(englishTexts());

    expect(inShop($shop, fn () => app(AdviceTranslator::class)->translate($advice, 'en')))->toBeTrue();

    $sent = json_decode((string) $requests[0]['request']->getBody(), true);
    $english = $advice->refresh()->translations['en'];

    expect($sent['model'])->toBe('claude-haiku-5-5')
        ->and($sent['system'])->toContain('from Georgian into English')
        ->and(json_decode($sent['messages'][0]['content'], true)['actions'][0]['title'])->toBe('გადაიღეთ რილსი')
        ->and($sent['output_config']['format']['schema']['required'])->toBe(['summary', 'actions', 'worked', 'notWorking', 'campaigns', 'contentPlan'])
        ->and($english['summary'])->toBe('The month went well.')
        ->and($english['items'][0])->toBe(['kind' => 'content', 'title' => 'Film a reel', 'detail' => 'Reels worked.', 'steps' => ['Film it on Monday.'], 'impact' => null, 'productId' => null])
        ->and($english['report']['campaigns'][0])->toMatchArray(['name' => 'Saturday ad', 'goal' => 'messages', 'dailyBudget' => 10, 'days' => 5, 'offer' => null, 'caption' => 'Write to us'])
        ->and($english['report']['contentPlan'][0])->toMatchArray(['day' => 'Monday', 'time' => '21:00', 'format' => 'reel', 'idea' => 'Show the dress.']);

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('ads.advice.locale', 'en')
            ->where('ads.advice.translating', false)
            ->where('ads.advice.summary', 'The month went well.')
            ->where('ads.advice.items.0.title', 'Film a reel')
            ->where('ads.advice.worked.0.title', 'Reels work')
            ->where('ads.advice.campaigns.0.totalBudget', 50)
            ->where('ads.advice.contentPlan.0.day', 'Monday'));

    $owner->update(['locale' => 'ka']);

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('ads.advice.locale', 'ka')
            ->where('ads.advice.summary', 'თვე კარგი იყო.')
            ->where('ads.advice.items.0.title', 'გადაიღეთ რილსი'));
});

it('keeps no translation of the wrong shape, and does not try again for a while', function () {
    [, $shop] = ownerWithShop();
    $advice = georgianAdvice($shop);
    $requests = claudeAnswersInTurn(englishTexts(['actions' => []]));
    $translator = app(AdviceTranslator::class);

    expect(inShop($shop, fn () => $translator->translate($advice, 'en')))->toBeFalse()
        ->and($advice->refresh()->translations)->toBeNull()
        ->and($translator->mayTry($advice, 'en'))->toBeFalse()
        ->and(inShop($shop, fn () => $translator->translate($advice, 'en')))->toBeFalse()
        ->and($requests)->toHaveCount(1);
});

it('does not put a translation onto newer advice written in the meantime', function () {
    [, $shop] = ownerWithShop();
    $advice = georgianAdvice($shop);
    claudeAnswersInTurn(englishTexts());
    ShopAdvice::query()->withoutGlobalScopes()->whereKey($advice->id)->update(['generated_at' => now()->addMinute()]);

    expect(inShop($shop, fn () => app(AdviceTranslator::class)->translate($advice, 'en')))->toBeFalse()
        ->and($advice->fresh()->translations)->toBeNull();
});

it('translates new AI advice right after writing it', function () {
    [, $shop] = ownerWithShop(['locale' => 'ka']);
    $requests = claudeAnswersInTurn(
        ['summary' => 'თვე კარგი იყო.', 'worked' => [], 'notWorking' => [], 'actions' => [['kind' => 'content', 'title' => 'გადაიღეთ რილსი', 'detail' => 'რილსებმა იმუშავა.', 'steps' => [], 'impact' => null, 'productId' => null]], 'campaigns' => [], 'contentPlan' => []],
        ['summary' => 'The month went well.', 'actions' => [['title' => 'Film a reel', 'detail' => 'Reels worked.', 'steps' => [], 'impact' => '']], 'worked' => [], 'notWorking' => [], 'campaigns' => [], 'contentPlan' => []],
    );

    (new RefreshShopAdvice($shop->id, 'ka'))->handle(app(ShopAdvisor::class), app(AdviceTranslator::class), app(CurrentShop::class));

    $advice = ShopAdvice::query()->withoutGlobalScopes()->where('shop_id', $shop->id)->sole();

    expect($requests)->toHaveCount(2)
        ->and($advice->locale)->toBe('ka')
        ->and($advice->summary)->toBe('თვე კარგი იყო.')
        ->and($advice->translations['en']['summary'])->toBe('The month went well.')
        ->and($advice->translations['en']['items'][0]['title'])->toBe('Film a reel');
});

it('writes advice from the rules in every language, with no AI call', function () {
    [, $shop] = ownerWithShop(['locale' => 'en']);
    config(['services.anthropic.api_key' => '']);

    (new RefreshShopAdvice($shop->id, 'en'))->handle(app(ShopAdvisor::class), app(AdviceTranslator::class), app(CurrentShop::class));

    $advice = ShopAdvice::query()->withoutGlobalScopes()->where('shop_id', $shop->id)->sole();

    expect($advice->source)->toBe('rules')
        ->and(array_keys($advice->translations))->toBe(['ka'])
        ->and($advice->inLocale('ka'))->not->toBeNull();
});

it('shows the advice as written while it is translated into the page’s language in the background', function () {
    Queue::fake();
    [$owner, $shop] = ownerWithShop(['locale' => 'en']);
    georgianAdvice($shop);
    config(['services.anthropic.api_key' => 'test-key']);

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('ads.advice.locale', 'ka')
            ->where('ads.advice.translating', true)
            ->where('ads.advice.summary', 'თვე კარგი იყო.'));

    Queue::assertPushed(TranslateShopAdvice::class, fn (TranslateShopAdvice $job): bool => $job->shopId === $shop->id && $job->locale === 'en');
});

it('does not start a translation without the AI', function () {
    Queue::fake();
    [$owner, $shop] = ownerWithShop(['locale' => 'en']);
    georgianAdvice($shop);
    config(['services.anthropic.api_key' => '']);

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page->where('ads.advice.locale', 'ka')->where('ads.advice.translating', false));

    Queue::assertNothingPushed();
});
