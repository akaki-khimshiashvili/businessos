<?php

use App\Enums\WebsiteTemplate;
use App\Models\Appointment;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Support\Turnstile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

function turnstileOn(): void
{
    config([
        'services.turnstile.enabled' => true,
        'services.turnstile.site_key' => '1x00000000000000000000AA',
        'services.turnstile.secret' => 'secret-for-tests',
        'services.turnstile.expected_hosts' => [],
    ]);
}

function visitCount(Shop $shop): int
{
    return inShop($shop, fn (): int => Appointment::query()->count());
}

it('books when the captcha is on and Cloudflare accepts the token', function () {
    turnstileOn();
    Http::fake([Turnstile::VERIFY_URL => Http::response(['success' => true, 'hostname' => 'app.test'])]);
    [$shop, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['cf_turnstile_response' => 'good-token']))->assertCreated();

    expect(visitCount($shop))->toBe(1);
    Http::assertSent(fn (HttpRequest $request) => $request->url() === Turnstile::VERIFY_URL
        && $request['response'] === 'good-token' && $request['secret'] === 'secret-for-tests');
});

it('refuses with captcha_failed when the token is missing, and does not call Cloudflare', function () {
    turnstileOn();
    Http::fake();
    [$shop, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service))
        ->assertStatus(422)->assertJsonPath('reason', 'captcha_failed')
        ->assertJsonPath('message', 'Please confirm you are not a robot and try again.');

    expect(visitCount($shop))->toBe(0);
    Http::assertNothingSent();
});

it('refuses with captcha_failed when Cloudflare rejects the token', function () {
    turnstileOn();
    Http::fake([Turnstile::VERIFY_URL => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);
    [$shop, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['cf_turnstile_response' => 'bad']))
        ->assertStatus(422)->assertJsonPath('reason', 'captcha_failed');

    expect(visitCount($shop))->toBe(0);
});

it('refuses with captcha_unavailable and books nothing when Cloudflare cannot be reached', function () {
    turnstileOn();
    Http::fake([Turnstile::VERIFY_URL => fn () => throw new ConnectionException('timeout')]);
    [$shop, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['cf_turnstile_response' => 'token']))
        ->assertStatus(422)->assertJsonPath('reason', 'captcha_unavailable');

    expect(visitCount($shop))->toBe(0);
});

it('refuses when Cloudflare answers with a server error', function () {
    turnstileOn();
    Http::fake([Turnstile::VERIFY_URL => Http::response('oops', 500)]);
    [, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['cf_turnstile_response' => 'token']))
        ->assertStatus(422)->assertJsonPath('reason', 'captcha_unavailable');
});

it('refuses a token from a host that is not expected', function () {
    turnstileOn();
    config(['services.turnstile.expected_hosts' => ['app.test']]);
    Http::fake([Turnstile::VERIFY_URL => Http::response(['success' => true, 'hostname' => 'evil.example'])]);
    [, $service] = publicClinic();

    $this->postJson('/book/smile/appointments', bookingPayload($service, ['cf_turnstile_response' => 'token']))
        ->assertStatus(422)->assertJsonPath('reason', 'captcha_failed');
});

it('checks the token once and does not check a retry of a booking that already went through', function () {
    turnstileOn();
    Http::fake([Turnstile::VERIFY_URL => Http::response(['success' => true])]);
    [$shop, $service] = publicClinic();
    $payload = bookingPayload($service, ['cf_turnstile_response' => 'one-use']);

    $this->postJson('/book/smile/appointments', $payload)->assertCreated();
    Http::assertSentCount(1);

    $this->postJson('/book/smile/appointments', [...$payload, 'cf_turnstile_response' => null])->assertCreated();
    Http::assertSentCount(1);
    expect(visitCount($shop))->toBe(1);
});

it('changes nothing while the captcha is off or its keys are missing', function () {
    Http::fake();
    [$shop, $service] = publicClinic();

    config(['services.turnstile.enabled' => true, 'services.turnstile.site_key' => '1x', 'services.turnstile.secret' => null]);
    expect(Turnstile::enabled())->toBeFalse();

    $this->postJson('/book/smile/appointments', bookingPayload($service))->assertCreated();
    $this->get('/book/smile')->assertInertia(fn (Assert $page) => $page->where('turnstile.siteKey', null));

    expect(visitCount($shop))->toBe(1);
    Http::assertNothingSent();
});

it('gives the booking page and the clinic website the site key', function () {
    turnstileOn();
    [$shop] = publicClinic();
    ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'template' => WebsiteTemplate::Clinic, 'subdomain' => 'smile-clinic']);

    $this->get('/book/smile')->assertInertia(fn (Assert $page) => $page->where('turnstile.siteKey', '1x00000000000000000000AA'));
    $this->getJson('/storefront/smile-clinic/booking')->assertOk()->assertJsonPath('turnstileSiteKey', '1x00000000000000000000AA');
});

it('asks the clinic website bookings for the captcha too', function () {
    turnstileOn();
    Http::fake([Turnstile::VERIFY_URL => Http::response(['success' => true])]);
    [$shop, $service] = publicClinic();
    ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'template' => WebsiteTemplate::Clinic, 'subdomain' => 'smile-clinic']);

    $this->postJson('/storefront/smile-clinic/booking/appointments', bookingPayload($service))->assertStatus(422)->assertJsonPath('reason', 'captcha_failed');
    expect(visitCount($shop))->toBe(0);

    $this->postJson('/storefront/smile-clinic/booking/appointments', bookingPayload($service, ['cf_turnstile_response' => 'ok']))->assertCreated();
    expect(visitCount($shop))->toBe(1);
});

it('keeps the secret key out of every public answer', function () {
    turnstileOn();
    publicClinic();

    expect($this->get('/book/smile')->getContent())->not->toContain('secret-for-tests');
});
