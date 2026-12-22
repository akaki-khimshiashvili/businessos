<?php

use App\Enums\AuthCodePurpose;
use App\Enums\AuthEventType;
use App\Models\AuthEvent;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(fn () => Mail::fake());

/**
 * An owner whose shop already sells (a brand-new, empty shop lands on the first steps instead of the orders).
 */
function loginUser(): User
{
    [$owner, $shop] = ownerWithShop(['email' => 'owner@example.com', 'phone' => '+995599112233']);
    inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id]));

    return $owner;
}

/**
 * Password step followed by the emailed code step.
 */
function completeLogin($test, string $identifier, string $password = 'password', bool $trust = false, bool $remember = false)
{
    $test->post('/login', ['identifier' => $identifier, 'password' => $password, 'remember' => $remember])->assertRedirect(route('login.code'));

    return $test->post('/login/code', ['code' => lastEmailedCode(AuthCodePurpose::Login), 'trust_device' => $trust]);
}

it('logs in with email, password and the emailed code', function () {
    $user = loginUser();

    completeLogin($this, 'owner@example.com')->assertRedirect(route('home'));

    $this->assertAuthenticatedAs($user);
    expect(AuthEvent::where('type', AuthEventType::LoginSucceeded)->count())->toBe(1);
});

it('does not log in with a phone number: email is the only way in', function (string $phone) {
    loginUser();

    $this->post('/login', ['identifier' => $phone, 'password' => 'password'])->assertSessionHasErrors('identifier');
    $this->assertGuest();
})->with(['599 11 22 33', '+995 599-11-22-33', '995599112233']);

it('is case-insensitive for the email', function () {
    loginUser();

    completeLogin($this, '  OWNER@Example.COM ')->assertRedirect(route('home'));
    $this->assertAuthenticated();
});

it('does not sign in after the password step alone', function () {
    loginUser();

    $this->post('/login', ['identifier' => 'owner@example.com', 'password' => 'password'])->assertRedirect(route('login.code'));

    $this->assertGuest();
    $this->get('/orders')->assertRedirect(route('login'));
});

it('regenerates the session id on login', function () {
    loginUser();
    $this->get('/login');
    $before = session()->getId();

    completeLogin($this, 'owner@example.com');

    expect(session()->getId())->not->toBe($before);
});

it('gives the same error for a wrong password and an unknown account', function () {
    loginUser();

    $wrongPassword = $this->post('/login', ['identifier' => 'owner@example.com', 'password' => 'not-it'])->assertSessionHasErrors('identifier');
    $wrongMessage = session('errors')->first('identifier');

    $this->post('/login', ['identifier' => 'nobody@example.com', 'password' => 'not-it'])->assertSessionHasErrors('identifier');
    $unknownMessage = session('errors')->first('identifier');

    expect($wrongMessage)->toBe($unknownMessage);
    $this->assertGuest();
    Mail::assertNothingQueued();
});

it('logs failed attempts in the audit log', function () {
    $user = loginUser();

    $this->post('/login', ['identifier' => 'owner@example.com', 'password' => 'wrong']);
    $this->post('/login', ['identifier' => 'ghost@example.com', 'password' => 'wrong']);

    expect(AuthEvent::where('type', AuthEventType::LoginFailed)->count())->toBe(2)
        ->and(AuthEvent::where('type', AuthEventType::LoginFailed)->where('user_id', $user->id)->exists())->toBeTrue();
});

it('throttles after 5 failed attempts for the same identifier', function () {
    loginUser();

    foreach (range(1, 5) as $ignored) {
        $this->post('/login', ['identifier' => 'owner@example.com', 'password' => 'wrong']);
    }

    // Even the right password is refused while throttled.
    $this->post('/login', ['identifier' => 'owner@example.com', 'password' => 'password'])->assertSessionHasErrors('identifier');
    expect(session('errors')->first('identifier'))->toContain('Too many attempts');
    expect(AuthEvent::where('type', AuthEventType::LoginThrottled)->exists())->toBeTrue();
});

it('locks the account for an address after 10 wrong passwords from it, not for everyone', function () {
    $user = loginUser();

    foreach (range(1, 10) as $ignored) {
        RateLimiter::clear('login-ip:127.0.0.1');
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->post('/login', ['identifier' => 'owner@example.com', 'password' => 'wrong']);
        RateLimiter::clear('login:'.sha1('owner@example.com|10.0.0.1'));
        RateLimiter::clear('login-ip:10.0.0.1');
    }

    expect(AuthEvent::where('type', AuthEventType::AccountLocked)->exists())->toBeTrue();

    // The right password from the locked address is refused while it is locked.
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
        ->post('/login', ['identifier' => 'owner@example.com', 'password' => 'password'])
        ->assertSessionHasErrors('identifier');
    $this->assertGuest();

    // The real owner, from their own address, is not locked out.
    expect($user->fresh()->isLocked())->toBeFalse();
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])
        ->post('/login', ['identifier' => 'owner@example.com', 'password' => 'password'])
        ->assertRedirect(route('login.code'));

    // The lock expires.
    $this->travel(16)->minutes();
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
        ->post('/login', ['identifier' => 'owner@example.com', 'password' => 'password'])
        ->assertRedirect(route('login.code'));
});

it('resets the failure counter after a successful login', function () {
    $user = loginUser();

    $this->post('/login', ['identifier' => 'owner@example.com', 'password' => 'wrong']);
    expect($user->fresh()->failed_login_attempts)->toBe(1);

    $this->post('/login', ['identifier' => 'owner@example.com', 'password' => 'password']);
    expect($user->fresh()->failed_login_attempts)->toBe(0);
});

it('sets a remember-me cookie when asked', function () {
    loginUser();

    $response = completeLogin($this, 'owner@example.com', remember: true);

    $rememberCookie = collect($response->headers->getCookies())->first(fn ($cookie) => str_starts_with($cookie->getName(), 'remember_web_'));
    expect($rememberCookie)->not->toBeNull();
});

it('does not set a remember-me cookie by default', function () {
    loginUser();

    $response = completeLogin($this, 'owner@example.com', remember: false);

    $rememberCookie = collect($response->headers->getCookies())->first(fn ($cookie) => str_starts_with($cookie->getName(), 'remember_web_'));
    expect($rememberCookie)->toBeNull();
});

it('validates the login form', function () {
    $this->post('/login', [])->assertSessionHasErrors(['identifier', 'password']);
});
