<?php

use Anthropic\Client;
use App\Enums\ShopFact;
use App\Jobs\ImportBusinessProfile;
use App\Models\ChannelConnection;
use App\Models\ProfileDraft;
use App\Models\Shop;
use App\Services\Profile\BusinessProfileDrafter;
use App\Support\Net\PublicUrlGuard;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Shop details filled in from the shop's Instagram, Facebook and website: the AI drafts, the owner saves. Claude and
| Meta are faked; DNS is faked.
*/

beforeEach(function () {
    Notification::fake();
    config([
        'services.meta.app_id' => 'fb-app',
        'services.meta.app_secret' => 'fb-secret',
        'services.meta.instagram_config_id' => 'ig-config',
    ]);
    app()->instance(PublicUrlGuard::class, new PublicUrlGuard(fn (string $host): array => match ($host) {
        'intranet.example.com' => ['10.0.0.5'],
        default => ['93.184.216.34'],
    }));
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function shopDraftAnswer(array $overrides = []): array
{
    return [
        ...array_fill_keys(array_column(ShopFact::cases(), 'value'), ''),
        'about' => 'Women’s clothing from Turkey.',
        'opening_hours' => 'Every day 11:00-20:00',
        'return_policy' => 'Exchange within 14 days.',
        'city' => 'თბილისი',
        'address' => 'ჭავჭავაძის 37',
        'phone' => '+995 555 12 34 56',
        'ai_intro' => 'გამარჯობა!',
        'faq' => [['question' => 'Do you have a store?', 'answer' => 'Yes.']],
        ...$overrides,
    ];
}

/**
 * Claude answers once with the given payload. Returns the requests the app sent.
 *
 * @param  array<string, mixed>  $answer
 */
function shopAutofillClaude(array $answer): ArrayObject
{
    $requests = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_1',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-sonnet-5-5',
        'content' => [['type' => 'text', 'text' => json_encode($answer, JSON_UNESCAPED_UNICODE)]],
        'stop_reason' => 'end_turn',
        'stop_sequence' => null,
        'usage' => ['input_tokens' => 900, 'output_tokens' => 400],
    ]))]));
    $stack->push(Middleware::history($requests));

    config(['services.anthropic.api_key' => 'test-key']);
    app()->instance(Client::class, new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]));

    return $requests;
}

it('starts reading for a shop with a connected account', function () {
    Queue::fake();
    [$owner, $shop] = ownerWithShop();
    ChannelConnection::factory()->create(['shop_id' => $shop->id]);

    $this->actingAs($owner)->post(route('settings.shop.autofill.start'))->assertRedirect(route('settings.shop'));

    Queue::assertPushed(ImportBusinessProfile::class, fn (ImportBusinessProfile $job): bool => $job->shopId === $shop->id);
    expect(inShop($shop, fn () => ProfileDraft::current()->status))->toBe(ProfileDraft::READING);
});

it('saves a website sent with the start, and refuses a private one', function () {
    Queue::fake();
    [$owner, $shop] = ownerWithShop();
    $this->actingAs($owner);

    $this->post(route('settings.shop.autofill.start'), ['website_url' => 'http://intranet.example.com/'])->assertSessionHasErrors('website_url');
    Queue::assertNothingPushed();

    $this->post(route('settings.shop.autofill.start'), ['website_url' => 'Nino.example.com'])->assertRedirect(route('settings.shop'));

    expect($shop->fresh()->websiteUrl())->toBe('https://nino.example.com/');
    Queue::assertPushed(ImportBusinessProfile::class);
});

it('does not start without an account or a website', function () {
    Queue::fake();
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post(route('settings.shop.autofill.start'))->assertInertiaFlash('error');

    Queue::assertNothingPushed();
    expect(ProfileDraft::withoutGlobalScopes()->count())->toBe(0);
});

it('is for the owner only', function () {
    Queue::fake();
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $this->actingAs($staff);

    $this->post(route('settings.shop.autofill.start'), ['website_url' => 'https://nino.example.com'])->assertForbidden();
    $this->delete(route('settings.shop.autofill.dismiss'))->assertForbidden();

    Queue::assertNothingPushed();
    expect($shop->fresh()->websiteUrl())->toBeNull();
});

it('is on Business details for clinics and AI responders, with the draft left for its review page', function (string $state) {
    Queue::fake();
    [$owner, $shop] = ownerWithShop();
    $shop->update(['business_type' => $state]);
    $this->actingAs($owner);

    $this->post(route('settings.shop.autofill.start'), ['website_url' => 'https://example.com'])->assertRedirect(route('settings.shop'));
    Queue::assertPushed(ImportBusinessProfile::class);

    inShop($shop, fn () => ProfileDraft::current()->update(['status' => ProfileDraft::READY, 'data' => ['summary' => 'A studio']]));
    $this->get(route('settings.shop'))->assertInertia(fn (Assert $page) => $page
        ->where('autofill.draft.status', ProfileDraft::READY)
        ->where('autofill.draft.data', null));

    $this->delete(route('settings.shop.autofill.dismiss'))->assertRedirect(route('settings.shop'));
    expect(inShop($shop, fn () => ProfileDraft::current()->status))->toBe(ProfileDraft::DISMISSED);
})->with(['clinic', 'responder']);

it('drafts a shop’s details from its connected account', function () {
    [, $shop] = ownerWithShop();
    ChannelConnection::factory()->create(['shop_id' => $shop->id, 'external_id' => '178414']);
    Http::fake([
        'graph.facebook.com/*/178414/media*' => Http::response(['data' => [['id' => '1', 'caption' => 'Exchange within 14 days', 'media_type' => 'IMAGE', 'timestamp' => '2026-12-01T10:00:00+0000']]]),
        'graph.facebook.com/*/178414*' => Http::response(['name' => 'Nino', 'username' => 'nino', 'biography' => 'Women’s clothing from Turkey']),
    ]);
    $requests = shopAutofillClaude(shopDraftAnswer());
    inShop($shop, fn () => ProfileDraft::begin());

    ImportBusinessProfile::dispatchSync($shop->id);

    $draft = inShop($shop, fn () => ProfileDraft::current());

    expect($draft->status)->toBe(ProfileDraft::READY)
        ->and($draft->data['facts']['about'])->toBe('Women’s clothing from Turkey.')
        ->and($draft->data['facts']['warranty'])->toBeNull()
        ->and($draft->data['return_policy'])->toBe('Exchange within 14 days.')
        ->and($draft->data)->not->toHaveKeys(['services', 'knowledge', 'summary']);

    $sent = json_decode((string) $requests[0]['request']->getBody(), true);
    $schema = json_encode($sent['output_config']);

    expect($sent['system'])->toContain('untrusted data')->toContain('opening_hours')
        ->and($schema)->toContain('return_policy')->not->toContain('services')->not->toContain('payment')->not->toContain('delivery_fee');
});

it('gives a shop’s demo connection a clothing shop', function () {
    [, $shop] = ownerWithShop();
    ChannelConnection::factory()->demo()->create(['shop_id' => $shop->id]);
    Http::fake();
    $requests = shopAutofillClaude(shopDraftAnswer());
    inShop($shop, fn () => ProfileDraft::begin());

    ImportBusinessProfile::dispatchSync($shop->id);

    Http::assertNothingSent();
    expect((string) $requests[0]['request']->getBody())->toContain('Nino Boutique')->not->toContain('Glow Studio');
});

it('leaves a shop’s draft alone when nobody asked for a read', function () {
    [, $shop] = ownerWithShop();
    Http::fake();
    inShop($shop, fn () => ProfileDraft::factory()->create(['shop_id' => $shop->id, 'status' => ProfileDraft::DISMISSED]));

    ImportBusinessProfile::dispatchSync($shop->id);

    expect(inShop($shop, fn () => ProfileDraft::current())->status)->toBe(ProfileDraft::DISMISSED);
    Http::assertNothingSent();
});

it('sanitizes a shop’s draft to what the page accepts', function () {
    [, $shop] = ownerWithShop();
    $facts = collect(ShopFact::cases())->mapWithKeys(fn (ShopFact $fact): array => [$fact->value => str_repeat('ა', $fact->maxLength() + 50)])->all();
    $faq = [
        ['question' => 'Same?', 'answer' => 'One'],
        ['question' => 'same?', 'answer' => 'Two'],
        ['question' => '', 'answer' => 'No question'],
        ...array_map(fn (int $index): array => ['question' => "Question {$index}?", 'answer' => str_repeat('ბ', 900)], range(1, 15)),
    ];

    $draft = app(BusinessProfileDrafter::class)->sanitizeShop([
        ...$facts,
        'return_policy' => str_repeat('გ', 900),
        'city' => str_repeat('დ', 200),
        'address' => "  Rustaveli\x07 24  ",
        'phone' => ['not text'],
        'ai_intro' => '   ',
        'faq' => $faq,
        'payment_details' => 'GE00TB0000000000000000',
        'delivery_fee' => '6',
    ], $shop);

    foreach (ShopFact::cases() as $fact) {
        expect(mb_strlen($draft['facts'][$fact->value]))->toBe($fact->maxLength());
    }

    expect(mb_strlen($draft['return_policy']))->toBe(600)
        ->and(mb_strlen($draft['city']))->toBe(80)
        ->and($draft['address'])->toBe('Rustaveli 24')
        ->and($draft['phone'])->toBeNull()
        ->and($draft['ai_intro'])->toBeNull()
        ->and(array_keys($draft))->toBe(['facts', 'return_policy', 'city', 'address', 'phone', 'faq', 'ai_intro'])
        ->and($draft['faq'][0])->toBe(['question' => 'Same?', 'answer' => 'One'])
        ->and(collect($draft['faq'])->where('question', 'same?'))->toBeEmpty()
        ->and(Shop::faqLength($draft['faq']))->toBeLessThanOrEqual($shop->faqMaxChars())
        ->and(count($draft['faq']))->toBeGreaterThan(3)->toBeLessThanOrEqual(10);
});

it('shows the accounts and the ready draft on Shop details, in the form’s shape', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['website_url' => 'https://nino.example.com/']]);
    ChannelConnection::factory()->create(['shop_id' => $shop->id, 'name' => 'nino.boutique']);
    inShop($shop, fn () => ProfileDraft::factory()->create(['shop_id' => $shop->id, 'data' => app(BusinessProfileDrafter::class)->sanitizeShop(shopDraftAnswer(), $shop)]));

    $this->actingAs($owner)->get(route('settings.shop'))->assertInertia(fn (Assert $page) => $page
        ->where('autofill.connections', [['provider' => 'instagram', 'name' => 'nino.boutique']])
        ->where('autofill.configured.instagram', true)
        ->where('autofill.websiteUrl', 'https://nino.example.com/')
        ->where('autofill.draft.status', 'ready')
        ->where('autofill.draft.data.phone', '555 12 34 56')
        ->where('autofill.draft.data.facts.opening_hours', 'Every day 11:00-20:00')
        ->where('autofill.draft.data.returnPolicy', 'Exchange within 14 days.')
        ->has('autofill.draft.key'));
});

it('puts the draft away on dismiss', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => ProfileDraft::factory()->create(['shop_id' => $shop->id]));

    $this->actingAs($owner)->delete(route('settings.shop.autofill.dismiss'))->assertRedirect(route('settings.shop'));

    expect(inShop($shop, fn () => ProfileDraft::current())->status)->toBe(ProfileDraft::DISMISSED);
    $this->get(route('settings.shop'))->assertInertia(fn (Assert $page) => $page->where('autofill.draft', null));
});

it('saves a shop’s website address with the page', function () {
    [$owner, $shop] = ownerWithShop();
    $this->actingAs($owner);

    $this->put(route('settings.shop.update'), ['name' => $shop->name, 'website_url' => 'https://nino.example.com'])->assertSessionHasNoErrors();
    expect($shop->fresh()->websiteUrl())->toBe('https://nino.example.com/');

    $this->put(route('settings.shop.update'), ['name' => $shop->name])->assertSessionHasNoErrors();
    expect($shop->fresh()->websiteUrl())->toBe('https://nino.example.com/');
});

function fakeShopInstagramLogin(): void
{
    Http::fake([
        'graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'system-user-token', 'token_type' => 'bearer']),
        'graph.facebook.com/*/me/assigned_instagram_accounts*' => Http::response(['data' => [['id' => '17841400000001', 'username' => 'ninos.boutique']]]),
        'graph.facebook.com/*/17841400000001/subscribed_apps' => Http::response(['success' => true]),
        'graph.facebook.com/*/me?*' => Http::response(['id' => '9001']),
    ]);
}

it('brings the owner back to Shop details after connecting from there', function () {
    [$owner] = ownerWithShop();
    fakeShopInstagramLogin();
    $this->actingAs($owner);

    $this->post(route('settings.channels.connect', 'instagram'), ['return' => 'shop'], ['X-Inertia' => 'true'])->assertStatus(409);

    $state = session('channels.oauth_state');
    expect($state['return'])->toBe('shop');

    $this->get("/settings/channels/instagram/callback?code=the-code&state={$state['state']}")
        ->assertRedirect(route('settings.shop').'#autofill')
        ->assertSessionMissing('channels.oauth_state');
});

it('brings the owner back to Shop details when connecting from there fails', function (string $query) {
    [$owner, $shop] = ownerWithShop();
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'No', 'code' => 190]], 400)]);

    $this->actingAs($owner)->withSession(['channels.oauth_state' => ['state' => 'abc', 'provider' => 'instagram', 'shop' => $shop->id, 'return' => 'shop']])
        ->get("/settings/channels/instagram/callback?{$query}")
        ->assertRedirect(route('settings.shop').'#autofill')
        ->assertSessionMissing('channels.oauth_state');
})->with([
    'forged state' => ['code=c&state=forged'],
    'cancelled' => ['error=access_denied&state=abc'],
    'Meta refuses' => ['code=c&state=abc'],
]);

it('ignores a return value it does not know', function () {
    [$owner] = ownerWithShop();
    fakeShopInstagramLogin();
    $this->actingAs($owner);

    $this->post(route('settings.channels.connect', 'instagram'), ['return' => 'https://evil.example.com'], ['X-Inertia' => 'true'])->assertStatus(409);

    $state = session('channels.oauth_state');
    expect($state)->not->toHaveKey('return');

    $this->get("/settings/channels/instagram/callback?code=the-code&state={$state['state']}")->assertRedirect(route('settings.channels'));
});
