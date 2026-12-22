<?php

use App\Enums\WebsiteTemplate;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Models\User;
use App\Services\Website\ClinicSiteBundle;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/*
| A clinic picks its website's look from eight designs: the choice is kept on an existing site, travels with the first
| deploy, and a preview shows the clinic's own data in any of them without saving or publishing anything.
*/

function designSite(Shop $shop, array $attributes = []): ShopWebsite
{
    return ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'template' => WebsiteTemplate::Clinic, 'subdomain' => 'smile-clinic', ...$attributes]);
}

/**
 * A clinic with a service and a doctor, and its owner.
 *
 * @return array{0: User, 1: Shop}
 */
function publicDesignClinic(): array
{
    [$owner, $shop] = bookingClinic();
    $shop->update(['name' => 'Smile Clinic', 'phone' => '+995322000000', 'address' => 'Rustaveli 1', 'booking_slug' => 'smile', 'booking_page_enabled' => true]);
    $service = clinicService($shop, 30, ['name' => 'Check-up', 'price' => 5000]);
    clinicDoctor($shop, [$service], ['name' => 'Dr Giorgi']);

    return [$owner, $shop->refresh()];
}

it('lists the eight designs with a preview address each', function () {
    [$owner] = bookingClinic();

    $this->actingAs($owner)->get(route('clinic-website.index'))->assertInertia(fn (Assert $page) => $page
        ->where('template', 'clinic')->where('publishedTemplate', null)->has('templates', 8)
        ->where('templates.0.value', 'clinic')->where('templates.0.label', 'Calm')->has('templates.0.description')
        ->where('templates.1.value', 'clinic-editorial')->where('templates.2.value', 'clinic-soft')->where('templates.3.value', 'clinic-bold')
        ->where('templates.3.previewUrl', route('clinic-website.preview', 'clinic-bold', false)));
});

it('keeps every clinic design out of the shop template choices', function () {
    [$owner, $shop] = ownerWithShop();
    ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]);

    expect(WebsiteTemplate::values())->not->toContain('clinic', 'clinic-editorial', 'clinic-soft', 'clinic-bold')
        ->and(WebsiteTemplate::clinicOptions())->toHaveCount(8)
        ->and(WebsiteTemplate::Atelier->isClinic())->toBeFalse()
        ->and(WebsiteTemplate::ClinicSoft->isClinic())->toBeTrue();

    foreach (['clinic', 'clinic-editorial', 'clinic-soft', 'clinic-bold'] as $value) {
        $this->actingAs($owner)->put('/website', ['template' => $value])->assertSessionHasErrors('template');
    }
});

it('saves the design of an existing site for the owner without publishing', function () {
    [$owner, $shop] = bookingClinic();
    $website = designSite($shop, ['settings' => ['published_template' => 'clinic']]);

    $this->actingAs($owner)->put(route('clinic-website.template'), ['template' => 'clinic-bold'])->assertSessionHasNoErrors();

    expect($website->refresh()->template)->toBe(WebsiteTemplate::ClinicBold)->and($website->status)->toBe(ShopWebsite::LIVE);
    $this->actingAs($owner)->get(route('clinic-website.index'))->assertInertia(fn (Assert $page) => $page->where('template', 'clinic-bold')->where('publishedTemplate', 'clinic'));
});

it('refuses a design from staff, a shop owner, and a value that is not a clinic design', function () {
    [$owner, $shop] = bookingClinic();
    $website = designSite($shop);
    [$shopOwner] = ownerWithShop();

    $this->actingAs(staffOf($shop))->put(route('clinic-website.template'), ['template' => 'clinic-soft'])->assertForbidden();
    $this->actingAs($shopOwner)->put('/clinic-website/template', ['template' => 'clinic-soft'])->assertNotFound();
    $this->actingAs($owner)->put(route('clinic-website.template'), ['template' => 'atelier'])->assertSessionHasErrors('template');
    $this->actingAs($owner)->put(route('clinic-website.template'), ['template' => 'nope'])->assertSessionHasErrors('template');

    expect($website->refresh()->template)->toBe(WebsiteTemplate::Clinic);
});

it('makes the site with the design chosen before the first deploy', function () {
    [$owner, $shop] = bookingClinic();

    $this->actingAs($owner)->post(route('clinic-website.publish'), ['subdomain' => 'smile-clinic', 'template' => 'clinic-editorial'])->assertSessionHasNoErrors();

    $website = inShop($shop, fn () => ShopWebsite::query()->sole());
    expect($website->template)->toBe(WebsiteTemplate::ClinicEditorial)
        ->and($website->status)->toBe(ShopWebsite::LIVE)
        ->and($website->settings['published_template'])->toBe('clinic-editorial');

    $this->actingAs($owner)->post(route('clinic-website.publish'), ['subdomain' => 'smile-clinic', 'template' => 'atelier'])->assertSessionHasErrors('template');
});

it('shows each design as a preview with the clinic data, saving and calling nothing', function (string $value) {
    Http::fake();
    [$owner, $shop] = publicDesignClinic();

    $response = $this->actingAs($owner)->get(route('clinic-website.preview', $value))->assertOk()
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertSee('Smile Clinic')->assertSee('Check-up')->assertSee('Dr Giorgi');

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Content-Type'))->toContain('text/html')
        ->and(inShop($shop, fn () => ShopWebsite::query()->count()))->toBe(0);
    Http::assertNothingSent();
})->with(['clinic', 'clinic-editorial', 'clinic-soft', 'clinic-bold']);

it('previews the saved design by default and refuses a design that is not a clinic one', function () {
    [$owner, $shop] = publicDesignClinic();

    $this->actingAs($owner)->get(route('clinic-website.preview'))->assertOk();
    $this->actingAs($owner)->get('/clinic-website/preview/atelier')->assertNotFound();
    $this->actingAs(staffOf($shop))->get(route('clinic-website.preview', 'clinic-soft'))->assertOk();
});

it('gives the page the design it should draw', function () {
    [$shop] = publicClinic();
    $website = designSite($shop, ['template' => WebsiteTemplate::ClinicSoft]);
    $seen = [];
    view()->composer('clinic-site', function ($view) use (&$seen): void {
        $seen[] = $view->getData()['template'];
    });

    app(ClinicSiteBundle::class)->page($website);
    app(ClinicSiteBundle::class)->page($website, template: WebsiteTemplate::ClinicBold);

    expect($seen)->toBe(['clinic-soft', 'clinic-bold']);
});
