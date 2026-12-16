<?php

use App\Enums\BusinessType;
use App\Enums\Plan;
use App\Models\ChannelConnection;
use App\Models\KnowledgeEntry;
use App\Models\Post;
use App\Models\Service;
use App\Models\Shop;
use App\Models\User;
use App\Services\Assistant\ResponderPrompt;
use App\Services\Help\HelpArticles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
| An AI responder only answers questions in chats from its services and knowledge: no orders, products, calendar or money.
*/

/**
 * @return array{0: User, 1: Shop}
 */
function ownerWithResponder(): array
{
    $shop = Shop::factory()->responder()->create();

    return [User::factory()->owner($shop)->create(), $shop];
}

it('signs a responder up on the responder trial plan', function () {
    Mail::fake();

    $this->get('/register?type=responder')->assertInertia(fn (Assert $page) => $page->component('Auth/Register')
        ->where('businessType', 'responder')
        ->where('trial.responderPlan', 'Plus'));

    $this->post('/register', [
        'business_type' => 'responder', 'name' => 'Nino Beridze', 'shop_name' => 'Glow Studio', 'country' => 'GE', 'email' => 'nino@example.com',
        'password' => 'Tbilisi-Shop-2026', 'password_confirmation' => 'Tbilisi-Shop-2026', 'terms' => '1',
    ])->assertRedirect(route('verification.notice'));

    $shop = Shop::sole();

    expect($shop->business_type)->toBe(BusinessType::Responder)
        ->and($shop->isResponder())->toBeTrue()
        ->and($shop->isShop())->toBeFalse()
        ->and($shop->isOnTrial())->toBeTrue()
        ->and($shop->plan())->toBe(Plan::ResponderPlus);
});

it('opens the responder’s own screens and starts at the chats', function () {
    [$owner] = ownerWithResponder();
    $this->actingAs($owner);

    foreach (['inbox.index', 'services.index', 'knowledge.index', 'settings.channels', 'settings.ai', 'settings.plan'] as $route) {
        $this->get(route($route))->assertOk();
    }

    $this->get(route('services.index'))->assertInertia(fn (Assert $page) => $page
        ->where('shop.businessType', 'responder')
        ->where('catalog', null)
        ->where('can.viewFinancials', false)
        ->where('can.orders', false)
        ->where('can.chats', true));
    $this->get('/login')->assertRedirect(route('inbox.index'));
    $this->get(route('home'))->assertRedirect(route('inbox.index'));
});

it('keeps a responder out of the shop and clinic screens', function () {
    [$owner] = ownerWithResponder();
    $this->actingAs($owner);

    foreach (['/orders', '/products', '/calendar', '/doctors', '/customers', '/money', '/website', '/start', '/services/1/calendar'] as $path) {
        $this->get($path)->assertNotFound();
    }
});

it('keeps an online shop out of the services and knowledge screens', function () {
    [$owner] = ownerWithShop();
    $this->actingAs($owner);

    $this->get(route('services.index'))->assertNotFound();
    $this->get(route('knowledge.index'))->assertNotFound();
});

it('lets a responder keep services and knowledge', function () {
    [$owner, $shop] = ownerWithResponder();
    $this->actingAs($owner);

    $this->post(route('services.store'), ['name' => 'Facial', 'category' => '', 'price' => '80', 'price_from' => false, 'duration_minutes' => 45, 'is_active' => true])->assertSessionHasNoErrors();
    $this->post(route('knowledge.store'), ['title' => 'Parking', 'body' => 'Free parking in the yard.', 'is_active' => true])->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Service::count()))->toBe(1)
        ->and(inShop($shop, fn () => KnowledgeEntry::count()))->toBe(1);
});

it('lists only the responder plans on the plan page', function () {
    [$owner] = ownerWithResponder();
    $this->actingAs($owner);

    $this->get(route('settings.plan'))->assertInertia(fn (Assert $page) => $page
        ->has('plans', 3)
        ->where('plans.0.id', 'responder_start')
        ->where('plans.1.id', 'responder_standard')
        ->where('plans.2.id', 'responder_plus')
        ->where('plans.1.popular', true)
        ->where('plans.0.productLimit', null)
        ->where('plans.0.doctorSeats', null));

    expect(Plan::forType(BusinessType::Responder))->toBe([Plan::ResponderStart, Plan::ResponderStandard, Plan::ResponderPlus])
        ->and(Plan::defaultFor(BusinessType::Responder))->toBe(Plan::ResponderStandard)
        ->and(Plan::ResponderStart->next())->toBe(Plan::ResponderStandard)
        ->and(Plan::ResponderPlus->next())->toBeNull()
        ->and(Plan::ResponderStandard->aiReplies())->toBe(12000);
});

it('writes the responder prompt from services and knowledge, without orders or bookings', function () {
    [, $shop] = ownerWithResponder();
    $shop->update(['name' => 'Glow Studio']);

    $prompt = inShop($shop, function () use ($shop): string {
        Service::create(['name' => 'Facial', 'price' => 8000, 'price_from' => true, 'description' => 'Deep cleansing.']);
        Service::create(['name' => 'Hidden service', 'price' => 100, 'is_active' => false]);
        KnowledgeEntry::create(['title' => 'Parking', 'body' => 'Free parking in the yard.']);

        return app(ResponderPrompt::class)->instructions($shop->fresh());
    });

    expect($prompt)->toContain('Glow Studio')
        ->toContain('Facial')
        ->toContain('Deep cleansing.')
        ->toContain('Free parking in the yard.')
        ->toContain('What the business wants you to know')
        ->not->toContain('Hidden service')
        ->not->toContain('Doctors who take bookings')
        ->not->toContain('"action"')
        ->and(array_keys(app(ResponderPrompt::class)->schema()['properties']))->toBe(['language', 'reply', 'handoff']);
});

it('saves a responder’s service as a name and a text only, whatever else is sent', function () {
    [$owner, $shop] = ownerWithResponder();
    $this->actingAs($owner);

    $this->post(route('services.store'), ['name' => 'Facial', 'description' => 'Deep cleansing, 80 GEL.', 'category' => 'Skin', 'price' => 'not a price', 'price_from' => true])->assertSessionHasNoErrors();

    $service = inShop($shop, fn () => Service::sole());
    expect($service)->description->toBe('Deep cleansing, 80 GEL.')->category->toBeNull()->price->toBeNull()->price_from->toBeFalse();

    inShop($shop, fn () => $service->update(['category' => 'Old', 'price' => 8000, 'price_from' => true]));
    $this->put(route('services.update', $service->id), ['name' => 'Facial', 'description' => 'New text', 'category' => 'Skin', 'price' => '90', 'price_from' => true])->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Service::sole()))->description->toBe('New text')->category->toBeNull()->price->toBeNull()->price_from->toBeFalse();
});

it('keeps a clinic’s category and price on save', function () {
    $shop = Shop::factory()->clinic()->create();
    $this->actingAs(User::factory()->owner($shop)->create());

    $this->post(route('services.store'), ['name' => 'Cleaning', 'category' => 'Hygiene', 'price' => '80', 'price_from' => true, 'duration_minutes' => 45])->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Service::sole()))->category->toBe('Hygiene')->price->toBe(8000)->price_from->toBeTrue();
});

it('gives Claude a responder’s services as name and text, with no price fields', function () {
    [, $shop] = ownerWithResponder();

    $prompt = inShop($shop, function () use ($shop): string {
        Service::create(['name' => 'Facial', 'category' => 'Skin care group', 'price' => 8000, 'price_from' => true, 'description' => "Deep cleansing.\nCosts 95 GEL."]);
        Service::create(['name' => 'Consultation']);

        return app(ResponderPrompt::class)->instructions($shop->fresh());
    });

    expect($prompt)->toContain("- Consultation\n- Facial: Deep cleansing. Costs 95 GEL.")
        ->toContain('Take prices and every other detail from that text')
        ->not->toContain('price on request')
        ->not->toContain('80 ₾')
        ->not->toContain('Skin care group')
        ->not->toContain('[Other]');
});

it('tells Claude to hand over a service that is not listed instead of turning the customer away', function () {
    [, $shop] = ownerWithResponder();

    $prompt = inShop($shop, fn (): string => app(ResponderPrompt::class)->instructions($shop->fresh()));

    expect($prompt)->toContain('never say or imply that the business does not offer it')
        ->toContain('Say the business does not offer something only when the facts below say so');
});

it('takes a responder’s service without a duration', function () {
    [$owner, $shop] = ownerWithResponder();
    $this->actingAs($owner);

    $this->post(route('services.store'), ['name' => 'Consultation', 'price' => '50', 'is_active' => true])->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Service::sole()->duration_minutes))->toBe(30);

    [$clinicOwner] = [User::factory()->owner(Shop::factory()->clinic()->create())->create()];
    $this->actingAs($clinicOwner)->post(route('services.store'), ['name' => 'Consultation'])->assertSessionHasErrors('duration_minutes');
});

it('saves a responder’s shop settings with the reduced field set', function () {
    [$owner, $shop] = ownerWithResponder();

    $this->actingAs($owner)->get(route('settings.shop'))->assertOk();
    $this->actingAs($owner)->put(route('settings.shop.update'), [
        'name' => 'Glow Studio', 'city' => 'Tbilisi', 'address' => 'Rustaveli 1',
        'faq' => [['question' => 'Open Sundays?', 'answer' => 'No.']], 'ai_intro' => 'Hello!',
    ])->assertSessionHasNoErrors();

    $shop->refresh();

    expect($shop->name)->toBe('Glow Studio')
        ->and($shop->settings['ai_intro'])->toBe('Hello!');
});

it('gives a responder no common questions, even ones saved earlier', function () {
    [, $shop] = ownerWithResponder();
    $shop->update(['settings' => [...($shop->settings ?? []), 'faq' => [['question' => 'Open Sundays?', 'answer' => 'No.']]]]);

    expect($shop->fresh()->faqItems())->toBe([])->and($shop->fresh()->faq())->toBeNull();
});

it('makes the demo responder once, however often it runs', function () {
    Mail::fake();

    $this->artisan('demo:responder', ['--password' => 'Demo-Responder-2026'])->assertSuccessful();
    $this->artisan('demo:responder')->assertSuccessful();

    $shop = Shop::sole();

    expect($shop->business_type)->toBe(BusinessType::Responder)
        ->and($shop->aiRepliesEnabled())->toBeTrue()
        ->and(inShop($shop, fn () => Service::count()))->toBe(6)
        ->and(inShop($shop, fn () => KnowledgeEntry::count()))->toBe(6)
        ->and(inShop($shop, fn () => Post::count()))->toBe(3);
});

it('gives a responder its own help articles', function () {
    $articles = app(HelpArticles::class);

    expect($articles->text('en', false, false, true))->not->toBe('')->not->toBe($articles->text('en', false, false));
});

it('lets a responder post to Instagram and Facebook and see the post insights, without products or marketing tabs', function () {
    Storage::fake(config('filesystems.default'));
    Queue::fake();
    [$owner, $shop] = ownerWithResponder();
    $account = inShop($shop, fn () => ChannelConnection::factory()->create(['shop_id' => $shop->id, 'external_id' => 'ig-1', 'is_demo' => true]));
    $this->actingAs($owner);

    $this->get(route('posts.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Posts/Index')
        ->where('products', [])
        ->where('can.posts', true)
        ->where('can.ads', false));
    $this->get(route('posts.create'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Posts/Create')
        ->where('products', [])
        ->where('productId', null));
    $this->getJson(route('posts.feed', ['account' => $account->id]))->assertOk();
    $this->getJson(route('posts.stats', ['account' => $account->id, 'post' => 'demo-1']))->assertOk()->assertJsonPath('product', null);
    $this->getJson(route('posts.open', ['account' => $account->id, 'post' => 'demo-1']))->assertOk();

    $this->post(route('posts.store'), [
        'caption' => 'Open until 8 pm',
        'photos' => [UploadedFile::fake()->image('studio.jpg', 1080, 1350)],
        'accounts' => [$account->id],
        'when' => 'now',
    ])->assertRedirect(route('posts.index'));

    expect(inShop($shop, fn () => Post::count()))->toBe(1);
});

it('keeps the product side of posts and the shop screens away from a responder', function () {
    [$owner] = ownerWithResponder();
    $this->actingAs($owner);

    $this->putJson(route('posts.product'), [])->assertNotFound();
    $this->postJson(route('posts.caption'), [])->assertNotFound();
    $this->get(route('products.from-posts.create'))->assertNotFound();
    $this->get('/products')->assertNotFound();
    $this->get('/website')->assertNotFound();
    $this->get('/sales')->assertNotFound();
    $this->get('/marketing')->assertNotFound();
});

it('still lets a shop post, with its products', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get(route('posts.index'))->assertOk();
    $this->get(route('posts.create'))->assertOk();
});

it('shows a responder everything its AI answers from on the knowledge page', function () {
    [$owner, $shop] = ownerWithResponder();
    $shop->update(['city' => 'Tbilisi', 'settings' => [...($shop->settings ?? []), 'ai_intro' => 'Hello!']]);
    inShop($shop, function () use ($shop) {
        Service::factory()->for($shop)->create(['name' => 'Consultation', 'is_active' => true]);
        Service::factory()->for($shop)->create(['name' => 'Old offer', 'is_active' => false]);
    });

    $this->actingAs($owner)->get(route('knowledge.index'))->assertInertia(fn (Assert $page) => $page
        ->where('overview.city', 'Tbilisi')
        ->where('overview.aiIntro', 'Hello!')
        ->has('overview.services', 1)
        ->where('overview.services.0.name', 'Consultation'));

    $clinicOwner = User::factory()->owner(Shop::factory()->clinic()->create())->create();
    $this->actingAs($clinicOwner)->get(route('knowledge.index'))->assertInertia(fn (Assert $page) => $page->where('overview', null));
});
