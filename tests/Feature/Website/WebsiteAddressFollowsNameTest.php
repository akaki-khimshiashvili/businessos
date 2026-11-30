<?php

use App\Jobs\PublishWebsite;
use App\Models\ShopWebsite;
use App\Services\Website\Hosts\NetlifySiteHost;
use App\Services\Website\Hosts\SiteHost;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
| The website's address keeps in step with the shop's name: renamed in Settings, the site moves to the new name's
| address, or the closest free one when someone has it. The owner can turn that off, or choose any name by hand.
*/

it('moves the website to the new name when the shop is renamed', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['name' => 'ნინოს ბუტიკი']);
    $website = ShopWebsite::factory()->create(['shop_id' => $shop->id, 'subdomain' => 'ninos-butiki']);

    $this->actingAs($owner)->put('/settings/shop', ['name' => 'ანას სახლი'])->assertSessionHasNoErrors();

    expect($website->refresh()->subdomain)->toBe('anas-sakhli');
});

it('takes the closest free address when the new name is taken', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['name' => 'ნინოს ბუტიკი', 'city' => 'ბათუმი']);
    $website = ShopWebsite::factory()->create(['shop_id' => $shop->id, 'subdomain' => 'ninos-butiki']);
    ShopWebsite::factory()->create(['subdomain' => 'anas-sakhli']);

    $this->actingAs($owner)->put('/settings/shop', ['name' => 'ანას სახლი'])->assertSessionHasNoErrors();

    expect($website->refresh()->subdomain)->toBe('anas-sakhli-batumi');
});

it('keeps the address when the owner turned following off', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['name' => 'ნინოს ბუტიკი']);
    $website = ShopWebsite::factory()->create(['shop_id' => $shop->id, 'subdomain' => 'my-own-name', 'settings' => ['follow_name' => false]]);

    $this->actingAs($owner)->put('/settings/shop', ['name' => 'ანას სახლი'])->assertSessionHasNoErrors();

    expect($website->refresh()->subdomain)->toBe('my-own-name');
});

it('saves the choice to follow the name from the address page', function () {
    [$owner, $shop] = ownerWithShop();
    $website = ShopWebsite::factory()->create(['shop_id' => $shop->id, 'subdomain' => 'ninos-butiki', 'settings' => ['tagline' => 'Hi']]);

    $this->actingAs($owner)->put('/website/address', ['subdomain' => 'ninos-butiki', 'follow_name' => false])->assertRedirect('/website');

    expect($website->refresh()->followsShopName())->toBeFalse()->and($website->tagline())->toBe('Hi');
});

it('keeps following the name after the look is saved', function () {
    [$owner, $shop] = ownerWithShop();
    $website = ShopWebsite::factory()->create(['shop_id' => $shop->id, 'settings' => ['follow_name' => false]]);

    $this->actingAs($owner)->put('/website', ['template' => 'market'])->assertSessionHasNoErrors();

    expect($website->refresh()->followsShopName())->toBeFalse();
});

it('offers free names close to a taken one', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['city' => 'თბილისი']);
    ShopWebsite::factory()->create(['subdomain' => 'nino']);
    ShopWebsite::factory()->create(['subdomain' => 'nino-tbilisi']);

    $this->actingAs($owner)->getJson('/website/address/check?name=nino')
        ->assertJson(['available' => false, 'alternatives' => ['nino-ge', 'nino-store', 'nino-online']]);
});

it('suggests the closest free address on the address page when the shop name is taken', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['name' => 'ნინოს ბუტიკი', 'city' => null]);
    ShopWebsite::factory()->create(['subdomain' => 'ninos-butiki']);

    $this->actingAs($owner)->get('/website/address')->assertInertia(fn ($page) => $page->where('suggestion', 'ninos-butiki-ge')->where('followName', true));
});

it('tries the next address when Netlify says the name is taken, and publishes the live site again', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['name' => 'ნინოს ბუტიკი', 'city' => null]);
    app()->bind(SiteHost::class, fn () => new NetlifySiteHost('test-token'));
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'subdomain' => 'ninos-butiki', 'host' => 'netlify', 'host_site_id' => 'site-123']);
    Http::fake([
        'api.netlify.com/api/v1/sites/site-123' => Http::sequence()
            ->push(['errors' => ['subdomain' => ['must be unique']]], 422)
            ->push(['id' => 'site-123'], 200),
    ]);
    Queue::fake();

    $this->actingAs($owner)->put('/settings/shop', ['name' => 'ანას სახლი'])->assertSessionHasNoErrors();

    expect($website->refresh()->subdomain)->toBe('anas-sakhli-ge')
        ->and($website->url)->toBe('https://anas-sakhli-ge.netlify.app');
    Queue::assertPushed(PublishWebsite::class);
});

it('keeps the old address and says so when no address can be claimed', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['name' => 'ნინოს ბუტიკი']);
    app()->bind(SiteHost::class, fn () => new NetlifySiteHost('test-token'));
    $website = ShopWebsite::factory()->create(['shop_id' => $shop->id, 'subdomain' => 'ninos-butiki', 'host' => 'netlify', 'host_site_id' => 'site-123']);
    Http::fake(['api.netlify.com/*' => Http::response('down', 503)]);

    $this->actingAs($owner)->put('/settings/shop', ['name' => 'ანას სახლი'])->assertSessionHasNoErrors();

    expect($website->refresh()->subdomain)->toBe('ninos-butiki')
        ->and($shop->refresh()->name)->toBe('ანას სახლი');
});
