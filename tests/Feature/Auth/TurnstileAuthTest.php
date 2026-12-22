<?php

use App\Mail\PasswordResetMail;
use App\Models\Shop;
use App\Models\User;
use App\Support\Turnstile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Mail::fake();
    config([
        'services.turnstile.enabled' => true,
        'services.turnstile.site_key' => '1x00000000000000000000AA',
        'services.turnstile.secret' => 'secret-for-tests',
        'services.turnstile.expected_hosts' => [],
    ]);
});

function signupData(array $overrides = []): array
{
    return [
        'name' => 'Nino Beridze',
        'shop_name' => 'Nino Boutique',
        'country' => 'GE',
        'email' => 'nino@example.com',
        'phone' => '555 12 34 56',
        'password' => 'Tbilisi-Shop-2026',
        'password_confirmation' => 'Tbilisi-Shop-2026',
        'terms' => '1',
        ...$overrides,
    ];
}

it('passes the site key to the sign-up and forgot-password pages', function () {
    $this->get('/register')->assertInertia(fn (Assert $page) => $page->where('turnstile.siteKey', '1x00000000000000000000AA'));
    $this->get('/forgot-password')->assertInertia(fn (Assert $page) => $page->where('turnstile.siteKey', '1x00000000000000000000AA'));

    config(['services.turnstile.enabled' => false]);

    $this->get('/register')->assertInertia(fn (Assert $page) => $page->where('turnstile.siteKey', null));
});

it('registers when Cloudflare accepts the token, verifying once', function () {
    Http::fake([Turnstile::VERIFY_URL => Http::response(['success' => true])]);

    $this->post('/register', signupData([Turnstile::FIELD => 'good']))->assertSessionHasNoErrors();

    expect(User::query()->where('email', 'nino@example.com')->exists())->toBeTrue();
    Http::assertSentCount(1);
});

it('does not register without a token', function () {
    Http::fake();

    $this->post('/register', signupData())->assertSessionHasErrors(['captcha' => 'Please confirm you are not a robot and try again.']);

    expect(User::query()->count())->toBe(0)->and(Shop::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('does not register when Cloudflare rejects the token', function () {
    Http::fake([Turnstile::VERIFY_URL => Http::response(['success' => false])]);

    $this->post('/register', signupData([Turnstile::FIELD => 'bad']))->assertSessionHasErrors('captcha');

    expect(User::query()->count())->toBe(0)->and(Shop::query()->count())->toBe(0);
});

it('asks to retry and creates nothing when Cloudflare is down at sign-up', function () {
    Http::fake([Turnstile::VERIFY_URL => fn () => throw new ConnectionException('down')]);

    $this->post('/register', signupData([Turnstile::FIELD => 'good']))
        ->assertSessionHasErrors(['captcha' => 'We could not run the security check right now. Please try again in a moment.']);

    expect(User::query()->count())->toBe(0)->and(Shop::query()->count())->toBe(0);
});

it('does not spend a token on an invalid sign-up form', function () {
    Http::fake();

    $this->post('/register', signupData(['email' => 'nope', Turnstile::FIELD => 'good']))->assertSessionHasErrors('email');

    Http::assertNothingSent();
});

it('emails a reset link only with a valid token', function () {
    [$owner] = ownerWithShop(['email' => 'owner@example.com']);
    Http::fake([Turnstile::VERIFY_URL => Http::response(['success' => true])]);

    $this->post('/forgot-password', ['identifier' => 'owner@example.com', Turnstile::FIELD => 'good'])->assertSessionHasNoErrors();

    Mail::assertQueued(PasswordResetMail::class, fn ($mail) => $mail->hasTo('owner@example.com'));
    Http::assertSentCount(1);
});

it('sends no reset link without a token or with a rejected one', function () {
    ownerWithShop(['email' => 'owner@example.com']);
    Http::fake([Turnstile::VERIFY_URL => Http::response(['success' => false])]);

    $this->post('/forgot-password', ['identifier' => 'owner@example.com'])->assertSessionHasErrors('captcha');
    $this->post('/forgot-password', ['identifier' => 'owner@example.com', Turnstile::FIELD => 'bad'])->assertSessionHasErrors('captcha');

    Mail::assertNothingQueued();
});

it('asks to retry and sends nothing when Cloudflare is down on forgot-password', function () {
    ownerWithShop(['email' => 'owner@example.com']);
    Http::fake([Turnstile::VERIFY_URL => fn () => throw new ConnectionException('down')]);

    $this->post('/forgot-password', ['identifier' => 'owner@example.com', Turnstile::FIELD => 'good'])
        ->assertSessionHasErrors(['captcha' => 'We could not run the security check right now. Please try again in a moment.']);

    Mail::assertNothingQueued();
});

it('changes nothing while the captcha is off', function () {
    config(['services.turnstile.enabled' => false]);
    Http::fake();

    $this->post('/register', signupData())->assertSessionHasNoErrors();

    expect(User::query()->where('email', 'nino@example.com')->exists())->toBeTrue();
    Http::assertNothingSent();
});

it('lets only the sign-up and forgot-password forms load Turnstile under the strict policy', function () {
    app()->detectEnvironment(fn (): string => 'production');

    foreach (['/register', '/forgot-password'] as $path) {
        $policy = $this->get($path)->headers->get('Content-Security-Policy');

        expect($policy)->toContain("script-src 'self'")->and($policy)->toContain("frame-src 'self' https://challenges.cloudflare.com")
            ->and($policy)->toContain("connect-src 'self' https://challenges.cloudflare.com");
    }

    expect($this->get('/login')->headers->get('Content-Security-Policy'))->not->toContain('challenges.cloudflare.com');
});
