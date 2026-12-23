<?php

use App\Enums\WebsiteTemplate;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Services\Assistant\ClinicPrompt;
use App\Services\Booking\BookingLink;
use App\Services\Website\WebsitePublisher;
use Illuminate\Support\Facades\Http;

/*
| Customers who book by themselves are sent to the business's own website when it is online; the booking page in this app
| is for businesses without one.
*/

function onlineClinicSite(Shop $shop, array $attributes = []): ShopWebsite
{
    return ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'template' => WebsiteTemplate::Clinic, 'subdomain' => 'smile-tbilisi', 'url' => 'https://smile-tbilisi.netlify.app', 'settings' => ['opens_booking' => true], ...$attributes]);
}

it('sends people to the website while it is online, and to the booking page otherwise', function () {
    [$shop] = publicClinic();
    expect(BookingLink::for($shop))->toBe(route('book.show', 'smile'));

    $website = onlineClinicSite($shop);
    expect(BookingLink::for($shop))->toBe('https://smile-tbilisi.netlify.app/#book');

    $website->update(['status' => ShopWebsite::FAILED]);
    expect(BookingLink::for($shop))->toBe('https://smile-tbilisi.netlify.app/#book');

    $website->update(['status' => ShopWebsite::OFFLINE]);
    expect(BookingLink::for($shop))->toBe(route('book.show', 'smile'));

    $website->update(['status' => ShopWebsite::LIVE, 'published_at' => null, 'url' => null]);
    expect(BookingLink::for($shop))->toBe(route('book.show', 'smile'));

    $shop->update(['booking_page_enabled' => false]);
    expect(BookingLink::for($shop))->toBeNull();
});

it('never uses the website of another business', function () {
    [$shop] = publicClinic();
    onlineClinicSite(Shop::factory()->clinic()->create());

    expect(BookingLink::for($shop))->toBe(route('book.show', 'smile'));
});

it('gives the assistant only the website address', function () {
    [$shop] = publicClinic();
    onlineClinicSite($shop);

    $said = inShop($shop, fn (): string => app(ClinicPrompt::class)->bookingPage($shop).app(ClinicPrompt::class)->website($shop));

    expect($said)->toContain('https://smile-tbilisi.netlify.app/#book')->not->toContain('/book/smile');
});

it('sends old links to the booking page on to the website', function () {
    [$shop] = publicClinic();
    $website = onlineClinicSite($shop);

    $this->get('/book/smile')->assertRedirect('https://smile-tbilisi.netlify.app/#book');
    // The website's own way out when its form cannot load must not come back to it.
    $this->get('/book/smile?direct=1')->assertOk();

    // A version published before the form could open by itself.
    $website->update(['settings' => []]);
    $this->get('/book/smile')->assertOk();

    $website->update(['settings' => ['opens_booking' => true], 'status' => ShopWebsite::OFFLINE]);
    $this->get('/book/smile')->assertOk();
});

it('keeps the closed page while bookings are switched off', function () {
    [$shop] = publicClinic(['enabled' => false]);
    onlineClinicSite($shop);

    $this->get('/book/smile')->assertOk();
});

it('publishes a website that opens the form from the link', function () {
    Http::fake();
    [$shop] = publicClinic();
    $website = onlineClinicSite($shop, ['settings' => [], 'host' => 'local']);

    app(WebsitePublisher::class)->publish($website);

    expect($website->refresh()->settings['opens_booking'] ?? null)->toBeTrue();
    $this->get('/s/smile-tbilisi')->assertOk()->assertSee('openFromLink', false)->assertSee('/book/smile?direct=1', false);
});

it('moves a saved website address along when the website is renamed', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['name' => 'Old', 'settings' => [...($shop->settings ?? []), 'website_url' => 'https://old-shop.netlify.app/']]);
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'subdomain' => 'old-shop', 'url' => 'https://old-shop.netlify.app']);

    inShop($shop, fn () => app(WebsitePublisher::class)->chooseAddress($shop, 'new-shop', $website, fn (): array => []));

    expect($shop->refresh()->settings['website_url'])->toBe($website->refresh()->url)->not->toContain('old-shop');
});
