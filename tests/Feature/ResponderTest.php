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
use App\Services\Help\ShopLookup;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
| An AI responder only answers questions in chats from what it wrote in "What the AI knows" (services and prices
| included): no services page, orders, products, calendar or money.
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

    foreach (['inbox.index', 'knowledge.index', 'settings.channels', 'settings.ai', 'settings.plan'] as $route) {
        $this->get(route($route))->assertOk();
    }

    $this->get(route('knowledge.index'))->assertInertia(fn (Assert $page) => $page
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

    foreach (['/orders', '/products', '/calendar', '/doctors', '/money', '/website', '/start', '/services/1/calendar'] as $path) {
        $this->get($path)->assertNotFound();
    }
});

it('keeps an online shop out of the services and knowledge screens', function () {
    [$owner] = ownerWithShop();
    $this->actingAs($owner);

    $this->get(route('services.index'))->assertNotFound();
    $this->get(route('knowledge.index'))->assertNotFound();
});

it('keeps a responder out of the services pages and requests', function () {
    [$owner, $shop] = ownerWithResponder();
    $service = inShop($shop, fn () => Service::factory()->for($shop)->create());
    $this->actingAs($owner);

    $this->get(route('services.index'))->assertNotFound();
    $this->post(route('services.store'), ['name' => 'Facial'])->assertNotFound();
    $this->put(route('services.update', $service->id), ['name' => 'Facial'])->assertNotFound();
    $this->patch(route('services.toggle', $service->id), ['is_active' => false])->assertNotFound();
    $this->delete(route('services.destroy', $service->id))->assertNotFound();

    expect(inShop($shop, fn () => Service::sole())->name)->toBe($service->name);
});

it('lets a responder keep knowledge', function () {
    [$owner, $shop] = ownerWithResponder();
    $this->actingAs($owner);

    $this->post(route('knowledge.store'), ['title' => 'Parking', 'body' => 'Free parking in the yard.', 'is_active' => true])->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => KnowledgeEntry::count()))->toBe(1);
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

it('writes the responder prompt from what the AI knows, without orders or bookings', function () {
    [, $shop] = ownerWithResponder();
    $shop->update(['name' => 'Glow Studio']);

    $prompt = inShop($shop, function () use ($shop): string {
        KnowledgeEntry::create(['title' => 'Facial', 'body' => 'Deep cleansing. Costs 95 GEL.']);
        KnowledgeEntry::create(['title' => 'Parking', 'body' => 'Free parking in the yard.']);
        KnowledgeEntry::create(['title' => 'Hidden offer', 'body' => 'Switched off.', 'is_active' => false]);

        return app(ResponderPrompt::class)->instructions($shop->fresh());
    });

    expect($prompt)->toContain('Glow Studio')
        ->toContain("## Facial\nDeep cleansing. Costs 95 GEL.")
        ->toContain('Free parking in the yard.')
        ->toContain('What the business wants you to know:')
        ->toContain('Take prices and every other detail from that text')
        ->not->toContain('Hidden offer')
        ->not->toContain('nothing is written yet')
        ->not->toContain('Doctors who take bookings')
        ->not->toContain('"action"')
        ->and(array_keys(app(ResponderPrompt::class)->schema()['properties']))->toBe(['language', 'reply', 'handoff', 'lead']);
});

it('gives Claude none of a responder’s old services rows', function () {
    [, $shop] = ownerWithResponder();

    $prompt = inShop($shop, function () use ($shop): string {
        Service::create(['name' => 'Laser peeling', 'category' => 'Skin care group', 'price' => 8000, 'price_from' => true, 'description' => 'Old row text.']);

        return app(ResponderPrompt::class)->instructions($shop->fresh());
    });

    expect($prompt)->toContain('What the business wants you to know: nothing is written yet. For any question about services or prices, hand off with "unsure".')
        ->not->toContain('Laser peeling')
        ->not->toContain('Old row text.')
        ->not->toContain('Skin care group')
        ->not->toContain('under "Services"');
});

it('keeps a clinic’s category and price on save', function () {
    $shop = Shop::factory()->clinic()->create();
    $this->actingAs(User::factory()->owner($shop)->create());

    $this->post(route('services.store'), ['name' => 'Cleaning', 'category' => 'Hygiene', 'price' => '80', 'price_from' => true, 'duration_minutes' => 45])->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Service::sole()))->category->toBe('Hygiene')->price->toBe(8000)->price_from->toBeTrue();
});

it('tells Claude to hand over a service that is not listed instead of turning the customer away', function () {
    [, $shop] = ownerWithResponder();

    $prompt = inShop($shop, fn (): string => app(ResponderPrompt::class)->instructions($shop->fresh()));

    expect($prompt)->toContain('never say or imply that the business does not offer it')
        ->toContain('Say the business does not offer something only when the facts below say so');
});

it('asks a clinic for a service’s duration', function () {
    $this->actingAs(User::factory()->owner(Shop::factory()->clinic()->create())->create())
        ->post(route('services.store'), ['name' => 'Consultation'])->assertSessionHasErrors('duration_minutes');
});

it('copies a responder’s services into what the AI knows, once, and leaves clinics alone', function () {
    [, $shop] = ownerWithResponder();
    $clinic = Shop::factory()->clinic()->create();

    inShop($shop, function () use ($shop): void {
        Service::factory()->for($shop)->create(['name' => 'Facial', 'description' => '  Deep cleansing, 80 GEL.  ', 'category' => null, 'price' => null, 'price_from' => false]);
        Service::factory()->for($shop)->create(['name' => 'Old offer', 'description' => null, 'price' => null, 'price_from' => false, 'is_active' => false]);
        Service::factory()->for($shop)->create(['name' => 'Massage', 'description' => 'One hour.', 'price' => 12050, 'price_from' => true]);
        Service::factory()->for($shop)->create(['name' => 'Parking', 'description' => 'Valet parking, 10 GEL.', 'price' => null, 'price_from' => false]);
        Service::factory()->for($shop)->create(['name' => 'Hours', 'description' => 'Open until 8.', 'price' => null, 'price_from' => false]);
        KnowledgeEntry::create(['title' => 'parking', 'body' => 'Free parking in the yard.']);
        KnowledgeEntry::create(['title' => 'HOURS', 'body' => 'Every day. Open until 8.']);
    });
    inShop($clinic, fn () => Service::factory()->for($clinic)->create(['name' => 'Cleaning']));

    $migration = require database_path('migrations/2026_12_17_121715_copy_responder_services_to_knowledge_entries.php');
    $migration->up();
    $migration->up();

    $entries = inShop($shop, fn () => KnowledgeEntry::query()->orderBy('id')->get()->map(fn (KnowledgeEntry $entry): array => [$entry->title, $entry->body, $entry->is_active])->all());

    expect($entries)->toBe([
        ['parking', 'Free parking in the yard.', true],
        ['HOURS', 'Every day. Open until 8.', true],
        ['Facial', 'Deep cleansing, 80 GEL.', true],
        ['Old offer', 'Old offer', false],
        ['Massage', "One hour.\nPrice: from 120.5 GEL", true],
        ['Parking (2)', 'Valet parking, 10 GEL.', true],
    ])
        ->and(inShop($shop, fn () => Service::count()))->toBe(5)
        ->and(inShop($clinic, fn () => KnowledgeEntry::count()))->toBe(0);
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
        ->and(inShop($shop, fn () => Service::count()))->toBe(0)
        ->and(inShop($shop, fn () => KnowledgeEntry::count()))->toBe(12)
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
    $shop->update(['city' => 'Tbilisi', 'address' => null, 'settings' => [...($shop->settings ?? []), 'ai_intro' => 'Hello!']]);
    inShop($shop, fn () => KnowledgeEntry::create(['title' => 'Consultation', 'body' => '50 GEL.']));

    $this->actingAs($owner)->get(route('knowledge.index'))->assertInertia(fn (Assert $page) => $page
        ->where('overview.city', 'Tbilisi')
        ->where('overview.address', null)
        ->where('overview.aiIntro', 'Hello!')
        ->where('overview.canEdit', true)
        ->missing('overview.services')
        ->has('entries', 1));

    $clinicOwner = User::factory()->owner(Shop::factory()->clinic()->create())->create();
    $this->actingAs($clinicOwner)->get(route('knowledge.index'))->assertInertia(fn (Assert $page) => $page->where('overview', null));
});

it('gives the app assistant no services tool for a responder', function () {
    [$owner, $shop] = ownerWithResponder();

    inShop($shop, function () use ($owner, $shop): void {
        app(CurrentShop::class)->set($shop, $owner->memberships()->first());
        $lookup = app(ShopLookup::class);

        expect(array_column($lookup->tools(), 'name'))->toBe(['shop_status'])
            ->and($lookup->run('list_services', []))->toContain('no access');
    });
});
