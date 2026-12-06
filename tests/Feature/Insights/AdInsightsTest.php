<?php

use Anthropic\Client;
use App\Enums\OrderStatus;
use App\Jobs\SyncAdAccount;
use App\Models\Ad;
use App\Models\AdAccount;
use App\Models\AdInsight;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShopAdvice;
use App\Services\Ads\AdSync;
use App\Services\Ads\MetaAdsClient;
use App\Services\Ads\ShopAdvisor;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Carbon::setTestNow('2026-12-03 12:00:00');
    config(['services.meta.app_id' => 'app-1', 'services.meta.app_secret' => 'secret']);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * One ad of the shop's ad account with its results on the given days (spend in tetri).
 *
 * @param  array<string, array<string, int>>  $days  date => results
 */
function adWithResults(Shop $shop, AdAccount $account, string $name, array $days, ?Product $product = null): Ad
{
    return inShop($shop, function () use ($shop, $account, $name, $days, $product) {
        $ad = Ad::factory()->create(['shop_id' => $shop->id, 'ad_account_id' => $account->id, 'name' => $name, 'product_id' => $product?->id]);

        foreach ($days as $date => $results) {
            AdInsight::query()->create(['shop_id' => $shop->id, 'ad_id' => $ad->id, 'date' => $date, 'spend' => 0, 'impressions' => 0, 'reach' => 0, 'clicks' => 0, 'engagements' => 0, 'messages' => 0, 'purchases' => 0, 'purchase_value' => 0, ...$results]);
        }

        return $ad;
    });
}

/**
 * Meta's answer to "which permissions did this login grant": all the app asks for unless told otherwise.
 *
 * @param  array<string, string>  $statuses  permission => granted | declined
 * @return array<string, mixed>
 */
function metaPermissions(array $statuses = []): array
{
    $statuses = [...array_fill_keys(MetaAdsClient::SCOPES, 'granted'), ...$statuses];

    return ['graph.facebook.com/*/me/permissions*' => Http::response(['data' => array_map(
        fn (string $permission, string $status): array => ['permission' => $permission, 'status' => $status],
        array_keys($statuses),
        $statuses,
    )])];
}

function adAccountOf(Shop $shop, array $attributes = []): AdAccount
{
    return inShop($shop, fn () => AdAccount::factory()->create(['shop_id' => $shop->id, ...$attributes]));
}

it('shows owners how to connect their ads, and keeps the tab from staff', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Marketing/Ads')
            ->where('ads.report', null)
            ->where('ads.configured', true)
            ->where('ads.advice', null));

    $this->actingAs($staff)->get(route('marketing.ads'))->assertForbidden();
    $this->actingAs($staff)->post(route('marketing.ads.demo'))->assertForbidden();
    $this->actingAs($staff)->post(route('marketing.advice'))->assertForbidden();
});

it('fills the Ads tab with demo ads for the shop’s own products, with advice, and removes them again', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => Product::factory()->count(3)->create(['shop_id' => $shop->id]));

    $this->actingAs($owner)->post(route('marketing.ads.demo'))->assertRedirect(route('marketing.ads'));

    $account = inShop($shop, fn () => AdAccount::sole());
    expect($account->is_demo)->toBeTrue()
        ->and(inShop($shop, fn () => Ad::query()->count()))->toBeGreaterThan(0)
        ->and(inShop($shop, fn () => ShopAdvice::sole()->source))->toBe('rules');

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('ads.report.account.isDemo', true)
            ->where('ads.report.summary.spend', fn (int $spend) => $spend > 0)
            ->has('ads.report.ads.0')
            ->has('ads.advice.items'));

    $this->actingAs($owner)->delete(route('marketing.ads.destroy'))->assertRedirect(route('marketing.ads'));

    expect(inShop($shop, fn () => AdAccount::query()->count()))->toBe(0)
        ->and(inShop($shop, fn () => Ad::query()->count()))->toBe(0)
        ->and(inShop($shop, fn () => ChatConversation::query()->whereNotNull('ad_external_id')->count()))->toBe(0);
});

it('brings ads and their daily results from Meta and links each ad to the product it shows', function () {
    [, $shop] = ownerWithShop();
    $dress = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი საღამოს კაბა']));
    $account = adAccountOf($shop, ['external_id' => 'act_77']);

    Http::fake([
        ...metaPermissions(),
        'graph.facebook.com/*/act_77/ads*' => Http::response(['data' => [
            ['id' => '120001', 'name' => 'შავი საღამოს კაბა — სთორი', 'effective_status' => 'ACTIVE', 'created_time' => '2026-11-10T10:00:00+0400',
                'campaign' => ['id' => '9001', 'name' => 'ზამთარი'], 'adset' => ['name' => 'თბილისი'], 'creative' => ['image_url' => 'https://cdn.example.com/ad.jpg', 'body' => 'ახალი კოლექცია']],
        ]]),
        'graph.facebook.com/*/act_77/insights*' => Http::response(['data' => [
            ['ad_id' => '120001', 'date_start' => '2026-12-01', 'spend' => '12.50', 'impressions' => '3400', 'reach' => '2100', 'clicks' => '80',
                'actions' => [['action_type' => 'post_engagement', 'value' => '140'], ['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '9']]],
            ['ad_id' => '120001', 'date_start' => '2026-12-02', 'spend' => '7.50', 'impressions' => '1600', 'reach' => '1200', 'clicks' => '40'],
        ]]),
    ]);

    inShop($shop, fn () => app(AdSync::class)->sync($account));

    $ad = inShop($shop, fn () => Ad::sole());
    expect($ad)
        ->external_id->toBe('120001')
        ->product_id->toBe($dress->id)
        ->campaign_name->toBe('ზამთარი')
        ->thumbnail_url->toBe('https://cdn.example.com/ad.jpg')
        ->and(inShop($shop, fn () => AdInsight::query()->sum('spend')))->toBe(2000)
        ->and(inShop($shop, fn () => AdInsight::query()->sum('messages')))->toBe(9)
        ->and($account->fresh()->synced_at)->not->toBeNull();
});

it('marks the account broken when Meta refuses, so the owner can connect again', function () {
    [, $shop] = ownerWithShop();
    $account = adAccountOf($shop, ['external_id' => 'act_77']);
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Error validating access token', 'code' => 190]], 400)]);

    inShop($shop, fn () => SyncAdAccount::dispatchSync($account->id));

    expect($account->fresh())->status->toBe(AdAccount::STATUS_ERROR)->last_error->toContain('access token');
});

it('counts the orders that came from an ad’s chats, and points out the ad spending without results', function () {
    [$owner, $shop] = ownerWithShop();
    $account = adAccountOf($shop);
    $good = adWithResults($shop, $account, 'კაბა — სთორი', ['2026-11-25' => ['spend' => 3000, 'messages' => 6, 'impressions' => 4000, 'clicks' => 90], '2026-11-26' => ['spend' => 2000, 'messages' => 4, 'impressions' => 3000, 'clicks' => 60]]);
    $poor = adWithResults($shop, $account, 'ქურთუკი — პოსტი', ['2026-11-25' => ['spend' => 9000, 'messages' => 1, 'impressions' => 9000, 'clicks' => 20]]);

    inShop($shop, function () use ($shop, $good) {
        $nino = Customer::factory()->create(['shop_id' => $shop->id]);
        $chat = ChatConversation::factory()->create(['shop_id' => $shop->id, 'customer_id' => $nino->id, 'ad_external_id' => $good->external_id, 'ad_started_at' => '2026-11-25 14:00:00']);

        // Ordered in the ad's chat, then again a week later: both count. A cancelled one and one long after do not.
        Order::factory()->create(['shop_id' => $shop->id, 'customer_id' => $nino->id, 'chat_conversation_id' => $chat->id, 'status' => OrderStatus::Delivered, 'total' => 12000, 'created_at' => '2026-11-25 15:00:00']);
        Order::factory()->create(['shop_id' => $shop->id, 'customer_id' => $nino->id, 'status' => OrderStatus::Delivered, 'total' => 8000, 'created_at' => '2026-12-02 11:00:00']);
        Order::factory()->create(['shop_id' => $shop->id, 'customer_id' => $nino->id, 'status' => OrderStatus::Cancelled, 'total' => 5000, 'created_at' => '2026-11-27 11:00:00']);
        Order::factory()->create(['shop_id' => $shop->id, 'status' => OrderStatus::Delivered, 'total' => 9900, 'created_at' => '2026-11-26 11:00:00']);
    });

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('ads.days', 30)
            ->where('ads.report.summary.spend', 14000)
            ->where('ads.report.summary.messages', 11)
            ->where('ads.report.summary.orders', 2)
            ->where('ads.report.summary.revenue', 20000)
            ->where('ads.report.ads.0.id', $good->id)
            ->where('ads.report.ads.0.orders', 2)
            ->where('ads.report.ads.0.chats', 1)
            ->where('ads.report.ads.0.costPerMessage', 500)
            ->where('ads.report.ads.0.returnOnSpend', 4)
            ->where('ads.report.highlights.mostOrders', $good->id)
            ->where('ads.report.highlights.wasteful', $poor->id)
            ->has('ads.report.daily', 30));
});

it('writes advice from rules without an AI key: stop the wasteful ad, back the one that sells, never restock', function () {
    [$owner, $shop] = ownerWithShop(['locale' => 'en']);
    $account = adAccountOf($shop);
    $good = adWithResults($shop, $account, 'Dress story', ['2026-11-25' => ['spend' => 5000, 'messages' => 10]]);
    adWithResults($shop, $account, 'Coat post', ['2026-11-25' => ['spend' => 9000, 'messages' => 0]]);

    inShop($shop, function () use ($shop, $good) {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Linen shirt']);
        $variant = ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'stock_qty' => 2]);
        $chat = ChatConversation::factory()->create(['shop_id' => $shop->id, 'ad_external_id' => $good->external_id, 'ad_started_at' => '2026-11-25 10:00:00']);

        foreach (range(1, 6) as $day) {
            $order = Order::factory()->create(['shop_id' => $shop->id, 'chat_conversation_id' => $chat->id, 'status' => OrderStatus::Delivered, 'total' => 5000, 'created_at' => "2026-11-2{$day} 12:00:00"]);
            $order->items()->create(['shop_id' => $shop->id, 'variant_id' => $variant->id, 'product_name' => 'Linen shirt', 'qty' => 1, 'unit_price' => 5000, 'unit_cost' => 2000]);
        }
    });

    $this->actingAs($owner)->post(route('marketing.advice'))->assertRedirect();

    $advice = inShop($shop, fn () => ShopAdvice::sole());
    $titles = collect($advice->items)->pluck('title')->all();

    expect($advice->source)->toBe('rules')
        ->and($advice->locale)->toBe('en')
        ->and($titles)->toContain('Stop or change “Coat post”', 'Give more budget to “Dress story”')
        ->and(collect($titles)->contains(fn (string $title) => str_starts_with($title, 'Restock')))->toBeFalse()
        ->and(collect($advice->items)->pluck('kind')->diff(ShopAdvisor::KINDS))->toBeEmpty();

    // Advice from the rules costs nothing, so it does not count towards the month's AI advice.
    expect($advice->ai_used)->toBe(0);
});

it('has the AI write a diagnosis and steps with how-to and impact, in the owner’s language', function () {
    [$owner, $shop] = ownerWithShop(['locale' => 'ka']);
    $dress = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი კაბა']));
    $requests = new ArrayObject;
    $answer = [
        'summary' => 'რეკლამამ 900 ლარი დახარჯა და 1 შეკვეთა მოიტანა: გაყიდვები ჩატში იკარგება.',
        'worked' => [], 'notWorking' => [], 'campaigns' => [], 'contentPlan' => [],
        'actions' => [
            ['kind' => 'ads', 'title' => 'გათიშეთ შავი კაბის რეკლამა', 'detail' => '315 ლარი, 0 შეკვეთა.', 'steps' => ['დღესვე გათიშეთ.', '  ', 'თანხა ზაფხულის კაბაზე გადაიტანეთ.'], 'impact' => '≈ 300 ლარი თვეში დაზოგილი', 'productId' => $dress->id],
            ['kind' => 'customers', 'title' => 'მისწერეთ მყიდველებს', 'detail' => '12 მყიდველი აღარ ყიდულობს.', 'steps' => [], 'impact' => null, 'productId' => 99999],
            ['kind' => 'unknown', 'title' => 'x', 'detail' => 'y', 'steps' => [], 'impact' => null, 'productId' => null],
        ],
    ];
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => json_encode($answer, JSON_UNESCAPED_UNICODE)]],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 900, 'output_tokens' => 300],
    ], JSON_UNESCAPED_UNICODE))]));
    $stack->push(Middleware::history($requests));
    config(['services.anthropic.api_key' => 'test-key']);
    app()->instance(Client::class, new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]));

    $advice = inShop($shop, fn () => app(ShopAdvisor::class)->refresh($shop, CarbonImmutable::now()));

    $sent = json_decode((string) $requests[0]['request']->getBody(), true);
    expect($sent['system'])->toContain('marketing director')->toContain('in Georgian')
        ->and($advice->source)->toBe('ai')
        ->and($advice->summary)->toBe($answer['summary'])
        ->and($advice->items)->toHaveCount(2)
        ->and($advice->items[0]['steps'])->toBe(['დღესვე გათიშეთ.', 'თანხა ზაფხულის კაბაზე გადაიტანეთ.'])
        ->and($advice->items[0]['impact'])->toBe('≈ 300 ლარი თვეში დაზოგილი')
        ->and($advice->items[0]['productId'])->toBe($dress->id)
        // A product the shop does not have is not linked.
        ->and($advice->items[1]['productId'])->toBeNull();

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('ads.advice.summary', $answer['summary'])
            ->where('ads.advice.locale', 'ka')
            ->where('ads.advice.items.0.impact', '≈ 300 ლარი თვეში დაზოგილი')
            ->where('ads.advice.items.0.productUrl', route('products.edit', $dress->id))
            ->where('ads.advice.items.1.steps', []));
});

it('lets the AI write a Business shop’s advice only 4 times a month, with Opus', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['plan' => 'business']]);
    config(['services.anthropic.api_key' => 'test-key']);
    $advice = inShop($shop, fn () => ShopAdvice::query()->create([
        'shop_id' => $shop->id, 'items' => [], 'source' => 'ai', 'locale' => 'ka',
        'generated_at' => now()->subDay(), 'ai_month' => '2026-12', 'ai_used' => 4,
    ]));

    expect(config('businessos.advisor.model'))->toBe('claude-opus-5-5');

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page->where('ads.advice.left', 0)->where('ads.advice.limit', 4)->where('ads.advice.canRefresh', false));
    $this->actingAs($owner)->post(route('marketing.advice'))->assertSessionHas('inertia.flash_data.error');

    // Used up: refreshing (also from the ads sync) leaves this month's advice as it is, without calling Claude.
    inShop($shop, fn () => app(ShopAdvisor::class)->refresh($shop, CarbonImmutable::now()));
    expect($advice->fresh()->generated_at->toDateTimeString())->toBe('2026-12-02 12:00:00');

    // A new month: 4 again.
    Carbon::setTestNow('2027-01-01 09:00:00');
    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page->where('ads.advice.left', 4)->where('ads.advice.canRefresh', true));
});

it('does not write new advice on every daily ads sync, only the first time', function () {
    [, $shop] = ownerWithShop();
    $account = adAccountOf($shop)->forceFill(['is_demo' => true, 'access_token' => null]);
    $account->save();

    inShop($shop, fn () => SyncAdAccount::dispatchSync($account->id));
    $first = inShop($shop, fn () => ShopAdvice::sole()->generated_at->toDateTimeString());

    Carbon::setTestNow('2026-12-04 07:00:00');
    inShop($shop, fn () => SyncAdAccount::dispatchSync($account->id));

    expect(inShop($shop, fn () => ShopAdvice::sole()->generated_at->toDateTimeString()))->toBe($first);
});

it('connects the Meta ad account after the Facebook login and fetches its ads in the background', function () {
    [$owner, $shop] = ownerWithShop();
    Queue::fake();
    Http::fake([
        'graph.facebook.com/*/oauth/access_token*' => Http::sequence()
            ->push(['access_token' => 'short'])
            ->push(['access_token' => 'long-token', 'expires_in' => 5184000]),
        ...metaPermissions(),
        'graph.facebook.com/*/me/businesses*' => Http::response(['data' => []]),
        'graph.facebook.com/*/me/adaccounts*' => Http::response(['data' => [['id' => 'act_55', 'name' => 'Nino Boutique', 'currency' => 'GEL']]]),
    ]);

    $this->actingAs($owner)->post(route('marketing.ads.connect'))->assertRedirect();
    $state = session('ads.oauth_state')['state'];

    // A login this shop did not start is refused.
    $this->actingAs($owner)->get(route('marketing.ads.callback', ['code' => 'abc', 'state' => 'forged']))->assertRedirect(route('marketing.ads'));
    expect(inShop($shop, fn () => AdAccount::query()->count()))->toBe(0);

    $this->actingAs($owner)->post(route('marketing.ads.connect'));
    $state = session('ads.oauth_state')['state'];
    $this->actingAs($owner)->get(route('marketing.ads.callback', ['code' => 'abc', 'state' => $state]))->assertRedirect(route('marketing.ads'));

    $account = inShop($shop, fn () => AdAccount::sole());
    expect($account)->external_id->toBe('act_55')->access_token->toBe('long-token')->is_demo->toBeFalse();
    Queue::assertPushed(SyncAdAccount::class, fn (SyncAdAccount $job) => $job->adAccountId === $account->id);
});

it('lets the owner pick the shop’s ad account when their login manages several', function () {
    [$owner, $shop] = ownerWithShop();
    Queue::fake();
    Http::fake([
        'graph.facebook.com/*/oauth/access_token*' => Http::sequence()->push(['access_token' => 'short'])->push(['access_token' => 'long-token']),
        ...metaPermissions(),
        'graph.facebook.com/*/me/businesses*' => Http::response(['data' => []]),
        'graph.facebook.com/*/me/adaccounts*' => Http::response(['data' => [
            ['id' => 'act_1', 'name' => 'Personal', 'currency' => 'USD'],
            ['id' => 'act_2', 'name' => 'Nino Boutique', 'currency' => 'GEL'],
        ]]),
    ]);

    $this->actingAs($owner)->post(route('marketing.ads.connect'));
    $this->actingAs($owner)->get(route('marketing.ads.callback', ['code' => 'abc', 'state' => session('ads.oauth_state')['state']]));

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page->has('ads.choose', 2)->where('ads.report', null));

    $this->actingAs($owner)->post(route('marketing.ads.choose'), ['account' => 'act_2'])->assertRedirect(route('marketing.ads'));

    expect(inShop($shop, fn () => AdAccount::sole()))->external_id->toBe('act_2')->currency->toBe('GEL')->access_token->toBe('long-token');
});

it('asks the Facebook login for everything reading ads and their results needs, again if switched off before', function () {
    [$owner] = ownerWithShop();

    $location = $this->actingAs($owner)->post(route('marketing.ads.connect'))->headers->get('Location');
    parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);

    expect(explode(',', $query['scope']))->toBe(['ads_read', 'business_management', 'pages_show_list', 'pages_read_engagement'])
        ->and($query['auth_type'])->toBe('rerequest');
});

it('does not connect when the login switched off reading ads', function () {
    [$owner, $shop] = ownerWithShop();
    Queue::fake();
    Http::fake([
        'graph.facebook.com/*/oauth/access_token*' => Http::sequence()->push(['access_token' => 'short'])->push(['access_token' => 'long-token']),
        ...metaPermissions(['ads_read' => 'declined']),
        'graph.facebook.com/*/me/adaccounts*' => Http::response(['data' => [['id' => 'act_55', 'name' => 'Nino Boutique', 'currency' => 'GEL']]]),
    ]);

    $this->actingAs($owner)->post(route('marketing.ads.connect'));
    $this->actingAs($owner)->get(route('marketing.ads.callback', ['code' => 'abc', 'state' => session('ads.oauth_state')['state']]))
        ->assertRedirect(route('marketing.ads'));

    expect(inShop($shop, fn () => AdAccount::query()->count()))->toBe(0);
    Queue::assertNothingPushed();
});

it('finds the ad accounts of the owner’s Business portfolios and points out the permissions left out', function () {
    [$owner, $shop] = ownerWithShop();
    Queue::fake();
    Http::fake([
        'graph.facebook.com/*/oauth/access_token*' => Http::sequence()->push(['access_token' => 'short'])->push(['access_token' => 'long-token']),
        ...metaPermissions(['pages_read_engagement' => 'declined']),
        'graph.facebook.com/*/me/adaccounts*' => Http::response(['data' => [['id' => 'act_1', 'name' => 'Personal', 'currency' => 'USD']]]),
        'graph.facebook.com/*/me/businesses*' => Http::response(['data' => [[
            'id' => 'biz-1',
            'owned_ad_accounts' => ['data' => [['id' => 'act_2', 'name' => 'Nino Boutique', 'currency' => 'GEL'], ['id' => 'act_1', 'name' => 'Personal', 'currency' => 'USD']]],
            'client_ad_accounts' => ['data' => [['id' => 'act_3', 'name' => 'Agency client', 'currency' => 'GEL']]],
        ]]]),
    ]);

    $this->actingAs($owner)->post(route('marketing.ads.connect'));
    $this->actingAs($owner)->get(route('marketing.ads.callback', ['code' => 'abc', 'state' => session('ads.oauth_state')['state']]));

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page->where('ads.choose', fn ($accounts) => collect($accounts)->pluck('external_id')->all() === ['act_1', 'act_2', 'act_3']));

    $this->actingAs($owner)->post(route('marketing.ads.choose'), ['account' => 'act_2']);

    expect(inShop($shop, fn () => AdAccount::sole()))->external_id->toBe('act_2')
        ->missingPermissions()->toBe(['pages_read_engagement']);

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page->where('ads.report.account.missingPermissions', ['pages_read_engagement']));
});

it('keeps the granted permissions current on every sync', function () {
    [, $shop] = ownerWithShop();
    $account = adAccountOf($shop, ['external_id' => 'act_77', 'permissions' => ['ads_read', 'pages_show_list', 'pages_read_engagement']]);

    Http::fake([
        'graph.facebook.com/*/act_77/*' => Http::response(['data' => []]),
        ...metaPermissions(),
    ]);

    inShop($shop, fn () => app(AdSync::class)->sync($account));

    expect($account->fresh()->missingPermissions())->toBe([]);
});

it('remembers the ad a buyer wrote from, and lets the shop answer that chat for 7 days', function () {
    [, $shop] = ownerWithShop();

    $chat = inShop($shop, fn () => ChatConversation::factory()->create([
        'shop_id' => $shop->id,
        'ad_external_id' => '6045',
        'ad_started_at' => now()->subDays(3),
        'messages' => [['fromShop' => false, 'text' => 'გამარჯობა', 'at' => now()->subDays(3)->toIso8601String()]],
    ]));

    expect($chat->dmWindowOpen())->toBeTrue();

    Carbon::setTestNow(now()->addDays(5));

    expect($chat->dmWindowOpen())->toBeFalse();
});

it('gives Starter one AI advice a month and Pro eight', function () {
    [$owner, $shop] = ownerWithShop();
    config(['services.anthropic.api_key' => 'test-key']);
    inShop($shop, fn () => ShopAdvice::query()->create([
        'shop_id' => $shop->id, 'items' => [], 'source' => 'ai', 'locale' => 'ka',
        'generated_at' => now()->subDay(), 'ai_month' => now()->format('Y-m'), 'ai_used' => 1,
    ]));

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page->where('ads.advice.limit', 1)->where('ads.advice.left', 0)->where('ads.advice.canRefresh', false));

    $shop->update(['settings' => ['plan' => 'pro']]);

    $this->actingAs($owner)->get(route('marketing.ads'))
        ->assertInertia(fn (Assert $page) => $page->where('ads.advice.limit', 8)->where('ads.advice.left', 7));
});
