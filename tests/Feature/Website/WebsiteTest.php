<?php

use App\Enums\WebsiteTemplate;
use App\Jobs\PublishWebsite;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Services\Website\Hosts\NetlifySiteHost;
use App\Services\Website\Hosts\SiteHost;
use App\Services\Website\StorefrontBundle;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
| The owner's side of the shop website: choosing the address, the look, publishing it (Netlify or this app).
*/

function clothingShop(Shop $shop): Shop
{
    $shop->update(['name' => 'ნინოს ბუტიკი', 'settings' => ['type' => 'clothing']]);

    return $shop;
}

function useNetlify(): void
{
    app()->bind(SiteHost::class, fn () => new NetlifySiteHost('test-token'));
}

it('sends the owner to choose an address first, suggesting one from the shop name', function () {
    [$owner, $shop] = ownerWithShop();
    clothingShop($shop);

    $this->actingAs($owner)->get('/website')->assertRedirect('/website/address');

    $this->actingAs($owner)->get('/website/address')
        ->assertInertia(fn ($page) => $page->component('Website/Address')->where('suggestion', 'ninos-butiki')->where('current', null));
});

it('creates the website with the template made for the kind of shop', function () {
    [$owner, $shop] = ownerWithShop();
    clothingShop($shop);

    $this->actingAs($owner)->put('/website/address', ['subdomain' => ' Ninos Butiki '])->assertRedirect('/website');

    $website = inShop($shop, fn () => ShopWebsite::query()->sole());
    expect($website->subdomain)->toBe('ninos-butiki')
        ->and($website->template)->toBe(WebsiteTemplate::Atelier)
        ->and($website->status)->toBe(ShopWebsite::DRAFT)
        ->and($website->host)->toBe('local');
});

it('refuses addresses that are taken, reserved or not web-safe', function (string $name) {
    [$owner] = ownerWithShop();
    ShopWebsite::factory()->create(['subdomain' => 'taken-name']);

    $this->actingAs($owner)->put('/website/address', ['subdomain' => $name])->assertSessionHasErrors('subdomain');
})->with(['taken-name', 'admin', 'ნინო', 'ab', 'nino.shop', 'a--b']);

it('tells whether a name is free while typing', function () {
    [$owner] = ownerWithShop();
    ShopWebsite::factory()->create(['subdomain' => 'taken-name']);

    $this->actingAs($owner)->getJson('/website/address/check?name=Taken Name')->assertJson(['name' => 'taken-name', 'available' => false]);
    $this->actingAs($owner)->getJson('/website/address/check?name=free-name')->assertJson(['available' => true]);
});

it('claims the name on Netlify and shows Netlify refusing a taken one', function () {
    [$owner, $shop] = ownerWithShop();
    useNetlify();
    Http::fake([
        'api.netlify.com/api/v1/sites' => Http::sequence()
            ->push(['errors' => ['subdomain' => ['must be unique']]], 422)
            ->push(['id' => 'site-123', 'name' => 'ninos-butiki'], 201),
    ]);

    $this->actingAs($owner)->put('/website/address', ['subdomain' => 'someone-elses'])->assertSessionHasErrors(['subdomain' => __('This address is taken. Try another name.')]);
    $this->actingAs($owner)->put('/website/address', ['subdomain' => 'ninos-butiki'])->assertRedirect('/website');

    $website = inShop($shop, fn () => ShopWebsite::query()->sole());
    expect($website->host)->toBe('netlify')->and($website->host_site_id)->toBe('site-123');
    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-token') && $request['name'] === 'ninos-butiki' && $request['built_with_badge_enabled'] === false);
});

it('publishes to Netlify as a zip upload and goes live', function () {
    [$owner, $shop] = ownerWithShop();
    useNetlify();
    $website = ShopWebsite::factory()->create(['shop_id' => $shop->id, 'subdomain' => 'ninos-butiki', 'host' => 'netlify', 'host_site_id' => 'site-123']);
    $this->mock(StorefrontBundle::class, fn ($mock) => $mock->shouldReceive('files')->once()->andReturn(['index.html' => '<!doctype html>', '_redirects' => '/* /index.html 200']));
    Http::fake([
        'api.netlify.com/api/v1/sites/site-123/deploys' => Http::response(['id' => 'deploy-1', 'state' => 'ready']),
        'api.netlify.com/api/v1/sites/site-123' => Http::response(['id' => 'site-123']),
    ]);

    $this->actingAs($owner)->post('/website/publish')->assertRedirect();

    $website->refresh();
    expect($website->status)->toBe(ShopWebsite::LIVE)
        ->and($website->url)->toBe('https://ninos-butiki.netlify.app')
        ->and($website->published_at)->not->toBeNull()
        ->and($website->published_by)->toBe($owner->id);
    Http::assertSent(fn ($request) => $request->hasHeader('Content-Type', 'application/zip') && str_starts_with($request->body(), "PK\x03\x04"));
});

it('shows why publishing failed and keeps the site that was live', function () {
    [$owner, $shop] = ownerWithShop();
    useNetlify();
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'host' => 'netlify', 'host_site_id' => 'site-123']);
    $this->mock(StorefrontBundle::class, fn ($mock) => $mock->shouldReceive('files')->andReturn(['index.html' => 'x']));
    Http::fake(['api.netlify.com/*' => Http::response('down', 503)]);

    $this->actingAs($owner)->post('/website/publish');

    $website->refresh();
    expect($website->status)->toBe(ShopWebsite::FAILED)
        ->and($website->error)->toBe(__('The hosting service did not answer. Try again in a few minutes.'))
        ->and($website->isPublic())->toBeTrue();
});

it('saves the look without publishing again: the site reads it with the products', function () {
    [$owner, $shop] = ownerWithShop();
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]);
    Queue::fake();

    $this->actingAs($owner)->put('/website', [
        'template' => 'lustre',
        'tagline' => 'Silver and gold',
        'about' => '',
        'show_sold_out' => false,
        'contacts' => ['instagram' => true, 'messenger' => false, 'whatsapp' => true],
    ])->assertRedirect();

    $website->refresh();
    expect($website->template)->toBe(WebsiteTemplate::Lustre)
        ->and($website->tagline())->toBe('Silver and gold')
        ->and($website->about())->toBeNull()
        ->and($website->showsSoldOut())->toBeFalse()
        ->and($website->offersContact('messenger'))->toBeFalse();
    Queue::assertNothingPushed();
});

it('republishes a live site on Netlify after a new look, so its pages never draw the old one first', function () {
    [$owner, $shop] = ownerWithShop();
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'host' => 'netlify', 'host_site_id' => 'site-123']);
    Queue::fake();

    $this->actingAs($owner)->put('/website', ['template' => 'lustre', 'look' => ['accent' => '#2463EB']])->assertRedirect();

    expect($website->refresh()->status)->toBe(ShopWebsite::PUBLISHING);
    Queue::assertPushed(PublishWebsite::class, fn (PublishWebsite $job) => $job->websiteId === $website->id);
});

it('republishes after renaming a live site on Netlify, so its pages carry the new address', function () {
    [$owner, $shop] = ownerWithShop();
    useNetlify();
    ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'subdomain' => 'old-name', 'host' => 'netlify', 'host_site_id' => 'site-123']);
    Http::fake(['api.netlify.com/api/v1/sites/site-123' => Http::response(['id' => 'site-123'])]);
    Queue::fake();

    $this->actingAs($owner)->put('/website/address', ['subdomain' => 'new-name'])->assertRedirect('/website');

    Http::assertSent(fn ($request) => $request->method() === 'PATCH' && $request['name'] === 'new-name');
    Queue::assertPushed(PublishWebsite::class);
});

it('lets staff see the website but not change it', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]);

    $this->actingAs($staff)->get('/website')->assertInertia(fn ($page) => $page->component('Website/Index')->where('canManage', false));
    $this->actingAs($staff)->put('/website', ['template' => 'market'])->assertForbidden();
    $this->actingAs($staff)->post('/website/publish')->assertForbidden();
    $this->actingAs($staff)->get('/website/address')->assertForbidden();
});

it('takes the site offline', function () {
    [$owner, $shop] = ownerWithShop();
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]);

    $this->actingAs($owner)->post('/website/offline')->assertRedirect();

    expect($website->refresh()->isPublic())->toBeFalse();
    $this->getJson("/storefront/{$website->subdomain}/catalog.json")->assertStatus(410);
});

it('lists the shelves and the products without a category', function () {
    [$owner, $shop] = ownerWithShop();
    ShopWebsite::factory()->create(['shop_id' => $shop->id]);
    inShop($shop, function () use ($shop) {
        Product::factory()->count(2)->create(['shop_id' => $shop->id, 'category' => 'კაბები']);
        Product::factory()->create(['shop_id' => $shop->id, 'category' => null]);
    });

    $this->actingAs($owner)->get('/website')->assertInertia(fn ($page) => $page
        ->where('shelves.categories', [['name' => 'კაბები', 'count' => 2]])
        ->where('shelves.uncategorized', 1));
});

it('shows the preview to the team, framed only by the app itself', function () {
    [$owner, $shop] = ownerWithShop();
    ShopWebsite::factory()->create(['shop_id' => $shop->id]);

    $this->actingAs($owner)->get('/website/preview')->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertSee('store-data', false);
});

it('keeps the owner’s style on top of the template, and only values the website knows', function () {
    [$owner, $shop] = ownerWithShop();
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'settings' => ['tagline' => 'Hi', 'follow_name' => false]]);

    $this->actingAs($owner)->put('/website', [
        'template' => 'atelier',
        'look' => ['accent' => '#2463EB', 'titleFont' => 'sans', 'titleWeight' => 700, 'corners' => 'round', 'photo' => '1 / 1', 'columns' => 3, 'theme' => 'dark', 'hero' => null],
    ])->assertSessionHasNoErrors();

    expect($website->refresh()->look())->toBe(['accent' => '#2463eb', 'titleFont' => 'sans', 'titleWeight' => 700, 'corners' => 'round', 'photo' => '1 / 1', 'columns' => 3, 'theme' => 'dark'])
        ->and($website->followsShopName())->toBeFalse();
    $this->getJson("/storefront/{$website->subdomain}/catalog.json")->assertJsonPath('look.accent', '#2463eb');

    $this->actingAs($owner)->put('/website', ['template' => 'atelier', 'look' => ['accent' => 'red', 'corners' => 'wavy']])
        ->assertSessionHasErrors(['look.accent', 'look.corners']);
});

it('opens the website editor in its own page for the owner, with everything the steps need', function () {
    [$owner, $shop] = ownerWithShop();
    clothingShop($shop);
    inShop($shop, fn () => ShopWebsite::factory()->create(['shop_id' => $shop->id, 'subdomain' => 'ninos-butiki', 'template' => WebsiteTemplate::Atelier]));

    $this->actingAs($owner)->get('/website/studio')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Website/Studio')
            ->where('website.subdomain', 'ninos-butiki')
            ->where('website.template', 'atelier')
            ->where('recommendedTemplate', 'atelier')
            ->has('templates', count(WebsiteTemplate::values()))
            ->has('fonts')
            ->has('channels'));
});

it('keeps staff out of the website editor, and sends the owner to choose an address first', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->get('/website/studio')->assertRedirect('/website/address');

    inShop($shop, fn () => ShopWebsite::factory()->create(['shop_id' => $shop->id]));
    $this->actingAs(staffOf($shop))->get('/website/studio')->assertForbidden();
});

it('keeps the owner’s menu and main button, and refuses values the website does not know', function () {
    [$owner, $shop] = ownerWithShop();
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]);

    $this->actingAs($owner)->put('/website', [
        'template' => 'atelier',
        'look' => ['nav' => 'centered', 'menu' => 'right', 'ctaLabel' => '  ნახე   კოლექცია ', 'ctaStyle' => 'outline', 'ctaTarget' => 'new', 'ctaSecond' => 'none'],
    ])->assertSessionHasNoErrors();

    expect($website->refresh()->look())->toBe(['nav' => 'centered', 'menu' => 'right', 'ctaLabel' => 'ნახე კოლექცია', 'ctaStyle' => 'outline', 'ctaTarget' => 'new', 'ctaSecond' => 'none']);
    $this->getJson("/storefront/{$website->subdomain}/catalog.json")->assertJsonPath('look.ctaLabel', 'ნახე კოლექცია')->assertJsonPath('look.nav', 'centered');

    $this->actingAs($owner)->put('/website', [
        'template' => 'atelier',
        'look' => ['nav' => 'sidebar', 'menu' => 'bottom', 'ctaLabel' => str_repeat('a', ShopWebsite::CTA_LABEL_MAX + 1), 'ctaStyle' => 'glow', 'ctaTarget' => 'home', 'ctaSecond' => 'new'],
    ])->assertSessionHasErrors(['look.nav', 'look.menu', 'look.ctaLabel', 'look.ctaStyle', 'look.ctaTarget', 'look.ctaSecond']);
});

it('keeps the editor’s unsaved changes as a draft without changing the website, and opens the editor with them', function () {
    [$owner, $shop] = ownerWithShop();
    $website = inShop($shop, fn () => ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'template' => WebsiteTemplate::Atelier, 'settings' => ['tagline' => 'Saved line']]));
    Queue::fake();

    $this->actingAs($owner)->postJson('/website/draft', [
        'template' => 'lustre',
        'look' => ['accent' => '#112233', 'ctaLabel' => 'Shop the drop'],
        'tagline' => 'Draft line',
        'about' => '',
        'show_sold_out' => true,
        'contacts' => ['instagram' => true, 'messenger' => true, 'whatsapp' => false],
    ])->assertOk();

    $website->refresh();
    expect($website->template)->toBe(WebsiteTemplate::Atelier)
        ->and($website->tagline())->toBe('Saved line')
        ->and($website->look())->toBe([]);
    Queue::assertNothingPushed();

    $this->actingAs($owner)->get('/website/studio')
        ->assertInertia(fn ($page) => $page->component('Website/Studio')
            ->where('website.tagline', 'Saved line')
            ->where('draft.template', 'lustre')
            ->where('draft.tagline', 'Draft line')
            ->where('draft.look.ctaLabel', 'Shop the drop')
            ->where('draft.contacts.whatsapp', false)
            ->has('draft.savedAt'));
    $this->actingAs($owner)->get('/website')->assertInertia(fn ($page) => $page->has('draft.savedAt'));
});

it('clears the draft once the changes are saved, or when the owner discards it', function () {
    [$owner, $shop] = ownerWithShop();
    $website = inShop($shop, fn () => ShopWebsite::factory()->create(['shop_id' => $shop->id]));
    $draft = ['template' => 'lustre', 'tagline' => 'Draft line', 'about' => '', 'show_sold_out' => true, 'contacts' => ['instagram' => true, 'messenger' => true, 'whatsapp' => true]];

    $this->actingAs($owner)->postJson('/website/draft', $draft)->assertOk();
    $this->actingAs($owner)->put('/website', $draft)->assertSessionHasNoErrors();
    expect($website->refresh()->draft())->toBeNull()
        ->and($website->tagline())->toBe('Draft line');

    $this->actingAs($owner)->postJson('/website/draft', $draft)->assertOk();
    $this->actingAs($owner)->deleteJson('/website/draft')->assertOk();
    expect($website->refresh()->draft())->toBeNull();
    $this->actingAs($owner)->get('/website/studio')->assertInertia(fn ($page) => $page->where('draft', null));
});

it('keeps staff from saving a draft', function () {
    [, $shop] = ownerWithShop();
    inShop($shop, fn () => ShopWebsite::factory()->create(['shop_id' => $shop->id]));

    $this->actingAs(staffOf($shop))->postJson('/website/draft', ['template' => 'lustre'])->assertForbidden();
    $this->actingAs(staffOf($shop))->deleteJson('/website/draft')->assertForbidden();
});
