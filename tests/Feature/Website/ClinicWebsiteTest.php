<?php

use App\Enums\WebsiteTemplate;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Services\Website\ClinicSiteBundle;
use Inertia\Testing\AssertableInertia as Assert;

/*
| A clinic's own website (name.netlify.app): made and published with one press, its page lists services and doctors, and
| Book buttons lead to the clinic's booking page.
*/

function clinicSite(Shop $shop, array $attributes = []): ShopWebsite
{
    return ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'template' => WebsiteTemplate::Clinic, 'subdomain' => 'smile-clinic', ...$attributes]);
}

it('deploys the clinic website with one press: address saved, booking page switched on, site live', function () {
    [$owner, $shop] = bookingClinic();
    $shop->update(['name' => 'Smile Clinic']);
    $service = clinicService($shop, 30, ['name' => 'Check-up', 'price' => 5000]);
    $doctor = clinicDoctor($shop, [], ['name' => 'Dr Giorgi']);

    $this->actingAs($owner)->get(route('clinic-website.index'))
        ->assertInertia(fn (Assert $page) => $page->component('Website/Clinic')->where('website', null)->where('suggestion', 'smile-clinic')->where('canManage', true));
    expect(inShop($shop, fn () => ShopWebsite::query()->count()))->toBe(0);

    $this->actingAs($owner)->post(route('clinic-website.publish'), ['subdomain' => 'Smile-Clinic'])->assertSessionHasNoErrors();

    $website = inShop($shop, fn () => ShopWebsite::query()->sole());
    expect($website->template)->toBe(WebsiteTemplate::Clinic)
        ->and($website->subdomain)->toBe('smile-clinic')
        ->and($website->status)->toBe(ShopWebsite::LIVE)
        ->and($website->isPublic())->toBeTrue()
        ->and($shop->fresh()->booking_page_enabled)->toBeTrue()
        ->and($shop->fresh()->booking_slug)->not->toBeNull()
        ->and(inShop($shop, fn () => $doctor->fresh()->services->pluck('id')->all()))->toBe([$service->id]);
});

it('shows the website card in booking settings, so the button is easy to find', function () {
    [$owner] = bookingClinic();

    $this->actingAs($owner)->get(route('booking.settings'))
        ->assertInertia(fn (Assert $page) => $page->component('Booking/Settings')->where('clinicWebsite.canManage', true)->where('clinicWebsite.website', null)->has('clinicWebsite.suggestion'));
});

it('serves the clinic site from this app when no outside host is set up', function () {
    [$owner, $shop] = bookingClinic();
    $shop->update(['name' => 'Smile Clinic']);
    clinicService($shop, 30, ['name' => 'Check-up']);
    clinicDoctor($shop, [], ['name' => 'Dr Giorgi']);

    $this->actingAs($owner)->post(route('clinic-website.publish'), ['subdomain' => 'smile-clinic']);

    $this->get('/s/smile-clinic')->assertOk()->assertSee('Smile Clinic')->assertSee('Check-up')->assertSee('Dr Giorgi');
});

it('builds the static site files with services, doctors and the booking link, escaping everything', function () {
    [$shop] = publicClinic(service: ['name' => 'Cleaning <script>alert(1)</script>', 'category' => 'Dental', 'price' => 5000, 'price_from' => true], doctor: ['name' => 'Dr <b>Giorgi</b>', 'specialty' => 'Dentist']);
    $website = clinicSite($shop, ['settings' => ['tagline' => 'Smiles & more', 'about' => null]]);

    $files = app(ClinicSiteBundle::class)->files($website);
    $html = $files['index.html'];

    expect(array_keys($files))->toEqualCanonicalizing(['index.html', 'robots.txt', '_redirects'])
        ->and($files['_redirects'])->toContain('/index.html  200')
        ->and($html)->toContain('Smile Clinic')->toContain('Dental')->toContain('Dentist')->toContain('Smiles &amp; more')
        ->toContain('Cleaning &lt;script&gt;alert(1)&lt;/script&gt;')->toContain('Dr &lt;b&gt;Giorgi&lt;/b&gt;')
        ->toContain(route('book.show', 'smile'))->toContain('/storefront/smile-clinic/clinic.html')
        ->not->toContain('<script>alert(1)')->not->toContain('<b>Giorgi');
});

it('serves the live services and doctors for the site to refresh itself, with CORS', function () {
    [$shop] = publicClinic();
    clinicSite($shop);

    $this->get('/storefront/smile-clinic/clinic.html')->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertHeader('Cache-Control', 'max-age=60, public')
        ->assertSee('Check-up')->assertSee('Dr Giorgi')->assertSee(route('book.show', 'smile'));
    $this->call('OPTIONS', '/storefront/smile-clinic/clinic.html')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
});

it('answers 404 for an unknown or shop website and 410 once taken offline', function () {
    [$shop] = publicClinic();
    $website = clinicSite($shop);
    ShopWebsite::factory()->live()->create(['subdomain' => 'a-shop-site']);

    $this->get('/storefront/nowhere/clinic.html')->assertNotFound();
    $this->get('/storefront/a-shop-site/clinic.html')->assertNotFound();

    $website->update(['status' => ShopWebsite::OFFLINE]);
    $this->get('/storefront/smile-clinic/clinic.html')->assertStatus(410);
});

it('keeps the clinic website pages to clinics and the shop website pages to shops', function () {
    [$shopOwner] = ownerWithShop();
    [$clinicOwner] = bookingClinic();

    $this->actingAs($shopOwner)->get('/clinic-website')->assertNotFound();
    $this->actingAs($shopOwner)->post('/clinic-website/publish', ['subdomain' => 'whatever'])->assertNotFound();
    $this->actingAs($clinicOwner)->get('/website')->assertNotFound();
});

it('lets staff see but not deploy', function () {
    [, $shop] = bookingClinic();
    $staff = staffOf($shop);

    $this->actingAs($staff)->get(route('clinic-website.index'))->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    $this->actingAs($staff)->post(route('clinic-website.publish'), ['subdomain' => 'smile-clinic'])->assertForbidden();
    $this->actingAs($staff)->put(route('clinic-website.update'), ['tagline' => 'x'])->assertForbidden();
    expect(inShop($shop, fn () => ShopWebsite::query()->count()))->toBe(0);
});

it('checks whether an address is free, refuses a taken one and moves the site to a new one', function () {
    [$owner, $shop] = bookingClinic();
    ShopWebsite::factory()->create(['subdomain' => 'taken-name']);

    $this->actingAs($owner)->getJson(route('clinic-website.address.check', ['name' => 'Taken Name']))->assertJson(['name' => 'taken-name', 'available' => false]);
    $this->actingAs($owner)->getJson(route('clinic-website.address.check', ['name' => 'free-name']))->assertJson(['available' => true]);
    $this->actingAs($owner)->post(route('clinic-website.publish'), ['subdomain' => 'taken-name'])->assertSessionHasErrors('subdomain');

    $this->actingAs($owner)->post(route('clinic-website.publish'), ['subdomain' => 'first-name']);
    $this->actingAs($owner)->post(route('clinic-website.publish'), ['subdomain' => 'second-name']);

    $website = inShop($shop, fn () => ShopWebsite::query()->sole());
    expect($website->subdomain)->toBe('second-name')->and($website->status)->toBe(ShopWebsite::LIVE);
});

it('saves the words on the site and takes it offline', function () {
    [$owner, $shop] = bookingClinic();
    $this->actingAs($owner)->post(route('clinic-website.publish'), ['subdomain' => 'smile-clinic']);

    $this->actingAs($owner)->put(route('clinic-website.update'), ['tagline' => ' Family dentistry ', 'about' => ''])->assertSessionHasNoErrors();
    $website = inShop($shop, fn () => ShopWebsite::query()->sole());
    expect($website->tagline())->toBe('Family dentistry')->and($website->about())->toBeNull();

    $this->actingAs($owner)->post(route('clinic-website.offline'))->assertRedirect();
    expect($website->refresh()->isPublic())->toBeFalse();
});

it('keeps clinic websites out of the shop template choices', function () {
    [$owner, $shop] = ownerWithShop();
    ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]);

    expect(WebsiteTemplate::values())->not->toContain('clinic');
    $this->actingAs($owner)->put('/website', ['template' => 'clinic'])->assertSessionHasErrors('template');
});
