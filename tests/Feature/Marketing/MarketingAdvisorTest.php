<?php

use Anthropic\Client;
use App\Models\Product;
use App\Models\ShopAdvice;
use App\Services\Ads\MarketingFacts;
use App\Services\Ads\ShopAdvisor;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Carbon::setTestNow('2026-12-03 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Claude answers once with this JSON; returns the requests it was sent.
 *
 * @param  array<string, mixed>  $answer
 */
function claudeAdvises(array $answer): ArrayObject
{
    $requests = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => json_encode($answer, JSON_UNESCAPED_UNICODE)]],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 900, 'output_tokens' => 300],
    ], JSON_UNESCAPED_UNICODE))]));
    $stack->push(Middleware::history($requests));
    config(['services.anthropic.api_key' => 'test-key']);
    app()->instance(Client::class, new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]));

    return $requests;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function advisorAnswer(int $productId, array $overrides = []): array
{
    return [
        'summary' => 'თვე კარგი იყო.',
        'worked' => [['title' => 'რილსები მუშაობს', 'evidence' => '3 რილსმა 12 შეკვეთა მოიტანა.'], ['title' => '', 'evidence' => 'x']],
        'notWorking' => [['title' => 'ფასდაკლება', 'evidence' => 'გაყიდვები არ გაიზარდა.', 'fix' => 'შეწყვიტეთ.']],
        'actions' => [
            ['kind' => 'content', 'title' => 'გადაიღეთ რილსი', 'detail' => 'რილსებმა იმუშავა.', 'steps' => ['ორშაბათს გადაიღეთ.', ' ', 'ოთხშაბათს ატვირთეთ.'], 'impact' => null, 'productId' => $productId],
            ['kind' => 'channel', 'title' => 'გამოიყენეთ WhatsApp', 'detail' => 'ბევრი ჩატია.', 'steps' => [], 'impact' => '≈ 200 ლარი', 'productId' => 99999],
            ['kind' => 'stock', 'title' => 'დაამატეთ მარაგი', 'detail' => 'x', 'steps' => [], 'impact' => null, 'productId' => null],
        ],
        'campaigns' => [
            ['name' => 'შაბათის რეკლამა', 'goal' => 'messages', 'productIds' => [$productId, 99999], 'audience' => 'თბილისი', 'placements' => 'Instagram Reels', 'dailyBudget' => 5000, 'days' => 0, 'creative' => 'ვიდეო', 'caption' => str_repeat('ა', 400), 'offer' => null, 'measure' => '5 დღეში'],
            ['name' => 'ცუდი მიზანი', 'goal' => 'fame', 'productIds' => [], 'audience' => '', 'placements' => '', 'dailyBudget' => 10, 'days' => 5, 'creative' => '', 'caption' => '', 'offer' => null, 'measure' => ''],
        ],
        'contentPlan' => [
            ['day' => 'ორშაბათი', 'time' => '21:00', 'format' => 'reel', 'idea' => 'აჩვენეთ პერანგი.', 'productId' => $productId],
            ['day' => 'სამშაბათი', 'time' => 'საღამოს', 'format' => 'reel', 'idea' => 'ცუდი დრო.', 'productId' => null],
            ['day' => 'ოთხშაბათი', 'time' => '19:30', 'format' => 'video', 'idea' => 'ცუდი ფორმატი.', 'productId' => null],
            ['day' => 'ხუთშაბათი', 'time' => '20:15', 'format' => 'story', 'idea' => 'სთორი.', 'productId' => 12345],
        ],
        ...$overrides,
    ];
}

it('reads the new answer: keeps what is valid, drops unknown products and bad rows, clamps the campaign, and stores the report', function () {
    [, $shop] = ownerWithShop(['locale' => 'ka']);
    $product = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id]));
    $requests = claudeAdvises(advisorAnswer($product->id));

    $advice = inShop($shop, fn () => app(ShopAdvisor::class)->refresh($shop, CarbonImmutable::now()));

    expect($advice->source)->toBe('ai')
        ->and($advice->summary)->toBe('თვე კარგი იყო.')
        // The "stock" action is not a kind any more.
        ->and($advice->items)->toHaveCount(2)
        ->and($advice->items[0])->toMatchArray(['kind' => 'content', 'steps' => ['ორშაბათს გადაიღეთ.', 'ოთხშაბათს ატვირთეთ.'], 'productId' => $product->id])
        ->and($advice->items[1]['productId'])->toBeNull()
        ->and($advice->report['worked'])->toHaveCount(1)
        ->and($advice->report['notWorking'][0]['fix'])->toBe('შეწყვიტეთ.')
        ->and($advice->report['campaigns'])->toHaveCount(1)
        ->and($advice->report['campaigns'][0])->toMatchArray(['name' => 'შაბათის რეკლამა', 'goal' => 'messages', 'productIds' => [$product->id], 'dailyBudget' => 1000, 'days' => 1])
        ->and(mb_strlen($advice->report['campaigns'][0]['caption']))->toBe(300)
        ->and($advice->report['contentPlan'])->toHaveCount(2)
        ->and($advice->report['contentPlan'][0])->toMatchArray(['day' => 'ორშაბათი', 'time' => '21:00', 'format' => 'reel', 'productId' => $product->id])
        ->and($advice->report['contentPlan'][1]['productId'])->toBeNull();

    $sent = json_decode((string) $requests[0]['request']->getBody(), true);
    expect($sent['max_tokens'])->toBe(16000)
        ->and($sent['system'])->toContain('marketing director')->toContain('in Georgian')
        ->and($sent['messages'][0]['content'])->toStartWith("Today is 2026-12-03, Thursday. The shop's marketing numbers for the last 30 days compared with the 30 days before (JSON):\n")
        ->and($sent['output_config']['format']['schema']['required'])->toBe(['summary', 'worked', 'notWorking', 'actions', 'campaigns', 'contentPlan'])
        ->and($sent['output_config']['format']['schema']['properties']['actions']['items']['properties']['kind']['enum'])->toBe(['ads', 'content', 'offer', 'sell', 'customers', 'channel']);
});

it('uses the rules, with no report, when Claude gives no valid action', function () {
    [, $shop] = ownerWithShop(['locale' => 'en']);
    claudeAdvises(advisorAnswer(1, ['actions' => [['kind' => 'stock', 'title' => 'x', 'detail' => 'y', 'steps' => [], 'impact' => null, 'productId' => null]]]));

    $advice = inShop($shop, fn () => app(ShopAdvisor::class)->refresh($shop, CarbonImmutable::now()));

    expect($advice->source)->toBe('rules')
        ->and($advice->report)->toBeNull()
        ->and($advice->ai_used)->toBe(0);
});

it('never makes restock or stock advice from the rules', function () {
    [, $shop] = ownerWithShop(['locale' => 'en']);
    [$unsold, $asked] = inShop($shop, fn () => [Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Old coat']), Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Red bag'])]);

    $facts = inShop($shop, fn () => app(MarketingFacts::class)->build($shop, CarbonImmutable::now()));
    $facts['products']['notSelling']['items'] = [['id' => $unsold->id, 'name' => 'Old coat', 'daysSinceSale' => null]];
    $facts['products']['askedButNotBought'] = [['id' => $asked->id, 'name' => 'Red bag', 'views' => 10, 'chats' => 4, 'orders' => 0, 'conversion' => 0.0]];

    $items = app(ShopAdvisor::class)->rules($facts, 'en');
    $titles = collect($items)->pluck('title')->implode(' | ');

    expect($titles)->toContain('Red bag')->toContain('Old coat')->not->toContain('Restock')
        ->and(collect($items)->pluck('kind')->diff(ShopAdvisor::KINDS))->toBeEmpty()
        ->and(collect($items)->pluck('kind'))->not->toContain('stock');
});

it('shows the report on the Ads page with product links, each campaign’s total budget and the owner’s settings', function () {
    [$owner, $shop] = ownerWithShop(['locale' => 'ka']);
    $product = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი კაბა']));
    claudeAdvises(advisorAnswer($product->id));
    $shop->update(['settings' => ['marketing' => ['goal' => 'new_buyers', 'budget' => 600, 'note' => 'ახალი კოლექცია']]]);
    inShop($shop, fn () => app(ShopAdvisor::class)->refresh($shop->refresh(), CarbonImmutable::now()));

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('ads.advisorSettings.goal', 'new_buyers')
            ->where('ads.advisorSettings.budget', 600)
            ->where('ads.advisorSettings.note', 'ახალი კოლექცია')
            ->where('ads.advisorSettings.goals', ['more_sales', 'new_buyers', 'repeat_buyers', 'move_slow_sellers', 'launch'])
            ->where('ads.advice.worked.0.title', 'რილსები მუშაობს')
            ->where('ads.advice.notWorking.0.fix', 'შეწყვიტეთ.')
            ->where('ads.advice.items.0.productUrl', route('products.edit', $product->id))
            ->where('ads.advice.campaigns.0.name', 'შაბათის რეკლამა')
            ->where('ads.advice.campaigns.0.dailyBudget', 1000)
            ->where('ads.advice.campaigns.0.days', 1)
            ->where('ads.advice.campaigns.0.totalBudget', 1000)
            ->where('ads.advice.campaigns.0.products', [['id' => $product->id, 'name' => 'შავი კაბა', 'url' => route('products.edit', $product->id)]])
            ->missing('ads.advice.campaigns.0.productIds')
            ->where('ads.advice.contentPlan.0.product', ['id' => $product->id, 'name' => 'შავი კაბა', 'url' => route('products.edit', $product->id)])
            ->where('ads.advice.contentPlan.1.product', null)
            ->where('ads.advice.contentPlan.1.time', '20:15'));
});

it('shows advice from before the report existed with empty lists', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => ShopAdvice::query()->create(['shop_id' => $shop->id, 'items' => [['kind' => 'ads', 'title' => 'a', 'detail' => 'b']], 'source' => 'rules', 'locale' => 'en', 'generated_at' => now()]));

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('ads.advice.worked', [])->where('ads.advice.notWorking', [])->where('ads.advice.campaigns', [])->where('ads.advice.contentPlan', [])
            ->where('ads.advisorSettings.goal', null)->where('ads.advisorSettings.budget', null));
});

it('lets the owner save the goal, monthly budget and a note, and clear them', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put(route('marketing.advisor.update'), ['goal' => 'repeat_buyers', 'budget' => 450, 'note' => '  Black Friday is coming  '])
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.success');

    expect($shop->refresh()->marketingSettings())->toBe(['goal' => 'repeat_buyers', 'budget' => 450, 'note' => 'Black Friday is coming']);

    $this->actingAs($owner)->put(route('marketing.advisor.update'), ['goal' => null, 'budget' => null, 'note' => null])->assertRedirect();

    expect($shop->refresh()->marketingSettings())->toBe(['goal' => null, 'budget' => null, 'note' => null]);
});

it('keeps the other shop settings when saving the marketing ones', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['plan' => 'pro']]);

    $this->actingAs($owner)->put(route('marketing.advisor.update'), ['goal' => 'launch', 'budget' => 100])->assertRedirect();

    expect($shop->refresh()->settings['plan'])->toBe('pro')->and($shop->marketingSettings()['goal'])->toBe('launch');
});

it('refuses a made-up goal, a negative or huge budget and a long note', function (array $input, string $field) {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->put(route('marketing.advisor.update'), $input)->assertSessionHasErrors($field);
})->with([
    'goal' => [['goal' => 'get_famous'], 'goal'],
    'negative budget' => [['budget' => -5], 'budget'],
    'huge budget' => [['budget' => 100001], 'budget'],
    'fraction' => [['budget' => 'a lot'], 'budget'],
    'long note' => [['note' => str_repeat('a', 301)], 'note'],
]);

it('keeps staff from changing the advisor’s settings', function () {
    [, $shop] = ownerWithShop();

    $this->actingAs(staffOf($shop))->put(route('marketing.advisor.update'), ['goal' => 'launch'])->assertForbidden();
    expect($shop->refresh()->marketingSettings()['goal'])->toBeNull();
});
