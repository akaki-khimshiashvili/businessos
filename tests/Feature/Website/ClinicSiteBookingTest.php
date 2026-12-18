<?php

use App\Enums\WebsiteTemplate;
use App\Models\Appointment;
use App\Models\Shop;
use App\Models\ShopWebsite;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;

/*
| A clinic website on another domain books through /storefront/{site}/booking: stateless JSON with CORS, the same
| rules and the same data as the /book/{slug} page.
*/

function bookingSite(Shop $shop, array $attributes = []): ShopWebsite
{
    return ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'template' => WebsiteTemplate::Clinic, 'subdomain' => 'smile-clinic', ...$attributes]);
}

function siteRange(): string
{
    return 'from='.now()->addDay()->toDateString().'&to='.now()->addDays(6)->toDateString();
}

beforeEach(function () {
    Cache::flush();
    RateLimiter::clear('x');
});

it('answers the preflight with the CORS headers', function () {
    foreach (['', '/availability', '/next-free', '/appointments'] as $path) {
        $this->call('OPTIONS', '/storefront/smile-clinic/booking'.$path)->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
            ->assertHeader('Access-Control-Allow-Headers', 'Accept, Content-Type, X-Requested-With')
            ->assertHeader('Access-Control-Max-Age', '86400');
    }
});

it('gives the site its clinic, services, doctors, rules, form token and links', function () {
    [$shop, $service] = publicClinic();
    bookingSite($shop);

    $response = $this->getJson('/storefront/smile-clinic/booking')->assertOk()->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertJsonPath('clinic.name', 'Smile Clinic')->assertJsonPath('services.0.id', $service->id)
        ->assertJsonPath('doctors.0.name', 'Dr Giorgi')->assertJsonStructure(['rules', 'today', 'formToken', 'links' => ['availability', 'nextFree', 'store', 'manage']]);

    expect($response->json('links.store'))->toEndWith('/storefront/smile-clinic/booking/appointments');
});

it('returns the same free times and next free times as the booking page', function () {
    [$shop, $service] = publicClinic();
    bookingSite($shop);
    $query = 'service_id='.$service->id.'&'.siteRange();

    $site = $this->getJson('/storefront/smile-clinic/booking/availability?'.$query)->assertOk()->assertHeader('Access-Control-Allow-Origin', '*');
    expect($site->json())->toBe($this->getJson('/book/smile/availability?'.$query)->json());

    $next = $this->getJson('/storefront/smile-clinic/booking/next-free?service_id='.$service->id)->assertOk();
    expect($next->json())->toBe($this->getJson('/book/smile/next-free?service_id='.$service->id)->json());
});

it('books without a session or CSRF token and returns the app’s own visit link', function () {
    [$shop, $service] = publicClinic();
    bookingSite($shop);
    $date = now('Asia/Tbilisi')->addDays(2)->toDateString();
    $times = $this->getJson('/storefront/smile-clinic/booking/availability?service_id='.$service->id.'&from='.$date.'&to='.$date)->json("slots.$date");
    $payload = bookingPayload($service, ['date' => $date, 'time' => $times[0]['time']]);

    $response = $this->postJson('/storefront/smile-clinic/booking/appointments', $payload)->assertCreated()
        ->assertHeader('Access-Control-Allow-Origin', '*')->assertJsonPath('visit.serviceName', 'Check-up');

    expect($response->json('manageUrl'))->toStartWith(route('book.show', 'smile').'/visit/')
        ->and($response->json('icsUrl'))->toContain('/book/smile/visit/')
        ->and(inShop($shop, fn () => Appointment::query()->count()))->toBe(1);

    $this->postJson('/storefront/smile-clinic/booking/appointments', $payload)->assertCreated();
    expect(inShop($shop, fn () => Appointment::query()->count()))->toBe(1);
});

it('answers an invalid booking with a 422 JSON error that carries the CORS headers', function () {
    [$shop, $service] = publicClinic();
    bookingSite($shop);

    $response = $this->post('/storefront/smile-clinic/booking/appointments', bookingPayload($service, ['name' => '', 'consent' => false]))
        ->assertStatus(422)->assertHeader('Access-Control-Allow-Origin', '*')->assertJsonValidationErrors(['name', 'consent']);

    $this->post('/storefront/smile-clinic/booking/appointments', bookingPayload($service, ['form_token' => Crypt::encryptString((string) now()->timestamp)]))
        ->assertStatus(422)->assertJsonValidationErrors(['form_token']);
});

it('refuses a service of another clinic', function () {
    [$shop, $service] = publicClinic();
    bookingSite($shop);
    [, $otherShop] = bookingClinic();
    $foreign = clinicService($otherShop, 30, ['name' => 'Elsewhere']);

    $this->getJson('/storefront/smile-clinic/booking/availability?service_id='.$foreign->id.'&'.siteRange())->assertStatus(409)->assertJsonPath('reason', 'service_gone')->assertHeader('Access-Control-Allow-Origin', '*');
    $this->postJson('/storefront/smile-clinic/booking/appointments', bookingPayload($foreign))->assertStatus(409)->assertJsonPath('reason', 'service_gone');
    expect(inShop($otherShop, fn () => Appointment::query()->count()))->toBe(0);
});

it('is closed while online booking is off', function () {
    [$shop, $service] = publicClinic(['enabled' => false]);
    bookingSite($shop);

    $this->getJson('/storefront/smile-clinic/booking/availability?service_id='.$service->id)->assertStatus(409)->assertJsonPath('closed', true)->assertJsonPath('reason', 'booking_off')->assertHeader('Access-Control-Allow-Origin', '*');
    $this->postJson('/storefront/smile-clinic/booking/appointments', bookingPayload($service))->assertStatus(409)->assertJsonPath('closed', true);
    $shop->update(['booking_page_enabled' => false]);
    $this->getJson('/storefront/smile-clinic/booking')->assertStatus(409)->assertJsonPath('closed', true);
    expect(inShop($shop, fn () => Appointment::query()->count()))->toBe(0);
});

it('answers 404 for an unknown, shop or non-public site and 410 once offline, all with CORS', function () {
    [$shop, $service] = publicClinic();
    $website = bookingSite($shop);
    ShopWebsite::factory()->live()->create(['subdomain' => 'a-shop-site']);

    foreach (['nowhere', 'a-shop-site'] as $site) {
        $this->getJson("/storefront/$site/booking/availability?service_id=1")->assertNotFound()->assertHeader('Access-Control-Allow-Origin', '*');
        $this->postJson("/storefront/$site/booking/appointments", bookingPayload($service))->assertNotFound()->assertHeader('Access-Control-Allow-Origin', '*');
    }

    $website->update(['status' => ShopWebsite::OFFLINE]);
    $this->getJson('/storefront/smile-clinic/booking')->assertStatus(410)->assertHeader('Access-Control-Allow-Origin', '*');
    expect(inShop($shop, fn () => Appointment::query()->count()))->toBe(0);
});

it('throttles bookings per address with the CORS headers on the 429', function () {
    [$shop, $service] = publicClinic();
    bookingSite($shop);

    foreach (range(1, 6) as $attempt) {
        $this->postJson('/storefront/smile-clinic/booking/appointments', bookingPayload($service, ['name' => '']))->assertStatus(422);
    }

    $this->postJson('/storefront/smile-clinic/booking/appointments', bookingPayload($service))->assertStatus(429)->assertHeader('Access-Control-Allow-Origin', '*');
});
