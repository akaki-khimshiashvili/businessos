<?php

use App\Enums\AuthCodePurpose;
use App\Mail\AuthCodeMail;
use App\Models\Product;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Services\Auth\AuthCodeService;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => Mail::fake());

/**
 * An owner whose shop already sells (a brand-new, empty shop lands on the first steps instead of the orders).
 */
function codeUser(array $attributes = []): User
{
    [$owner, $shop] = ownerWithShop(['email' => 'owner@example.com', ...$attributes]);
    inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id]));

    return $owner;
}

it('emails a login code after the correct password, with the address masked on screen', function () {
    codeUser();

    $this->post('/login', ['identifier' => 'owner@example.com', 'password' => 'password']);

    Mail::assertQueued(AuthCodeMail::class, fn (AuthCodeMail $mail) => $mail->hasTo('owner@example.com') && $mail->purpose === AuthCodePurpose::Login);
    $this->get('/login/code')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Auth/VerifyCode')
        ->where('mode', 'login')
        ->where('email', 'ow•••@example.com'));
});

it('redirects to login when there is no pending login', function () {
    $this->get('/login/code')->assertRedirect(route('login'));
    $this->post('/login/code', ['code' => '123456'])->assertRedirect(route('login'));
});

it('rejects a wrong code and stays signed out', function () {
    codeUser();
    $this->post('/login', ['identifier' => 'owner@example.com', 'password' => 'password']);
    $wrong = lastEmailedCode() === '000000' ? '111111' : '000000';

    $this->post('/login/code', ['code' => $wrong])->assertSessionHasErrors('code');
    $this->assertGuest();
});

it('expires the pending login after 10 minutes', function () {
    codeUser();
    $this->post('/login', ['identifier' => 'owner@example.com', 'password' => 'password']);
    $code = lastEmailedCode();

    $this->travel(11)->minutes();

    $this->post('/login/code', ['code' => $code])->assertRedirect(route('login'));
    $this->assertGuest();
});

it('cannot use a verify-email code to log in', function () {
    $user = codeUser();
    $this->actingAs($user);
    app(AuthCodeService::class)->send($user, AuthCodePurpose::VerifyEmail);
    $verifyCode = lastEmailedCode(AuthCodePurpose::VerifyEmail);
    auth()->logout();

    Mail::fake();
    $this->post('/login', ['identifier' => 'owner@example.com', 'password' => 'password']);
    $loginCode = lastEmailedCode(AuthCodePurpose::Login);

    if ($verifyCode !== $loginCode) {
        $this->post('/login/code', ['code' => $verifyCode])->assertSessionHasErrors('code');
        $this->assertGuest();
    }
});

it('skips the code on a trusted device', function () {
    $user = codeUser();

    $this->post('/login', ['identifier' => 'owner@example.com', 'password' => 'password']);
    $response = $this->post('/login/code', ['code' => lastEmailedCode(), 'trust_device' => true]);

    $cookie = $response->getCookie('bos_device');
    expect($cookie)->not->toBeNull()->and(TrustedDevice::where('user_id', $user->id)->count())->toBe(1);

    auth()->logout();
    Mail::fake();

    $this->withCookie('bos_device', $cookie->getValue())
        ->post('/login', ['identifier' => 'owner@example.com', 'password' => 'password'])
        ->assertRedirect(route('home'));

    $this->assertAuthenticatedAs($user);
    Mail::assertNothingQueued();
});

it('does not trust a device cookie that belongs to another user', function () {
    $other = User::factory()->create();
    $token = str_repeat('a', 64);
    TrustedDevice::create(['user_id' => $other->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDays(30)]);
    codeUser();

    $this->withCookie('bos_device', $token)
        ->post('/login', ['identifier' => 'owner@example.com', 'password' => 'password'])
        ->assertRedirect(route('login.code'));
});

it('does not trust an expired device', function () {
    $user = codeUser();
    $token = str_repeat('b', 64);
    TrustedDevice::create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->subMinute()]);

    $this->withCookie('bos_device', $token)
        ->post('/login', ['identifier' => 'owner@example.com', 'password' => 'password'])
        ->assertRedirect(route('login.code'));
});

it('always asks for a code when the email is not verified, and the code verifies it', function () {
    $user = codeUser(['email_verified_at' => null]);
    $token = str_repeat('c', 64);
    TrustedDevice::create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDays(30)]);

    $this->withCookie('bos_device', $token)
        ->post('/login', ['identifier' => 'owner@example.com', 'password' => 'password'])
        ->assertRedirect(route('login.code'));

    $this->post('/login/code', ['code' => lastEmailedCode()])->assertRedirect(route('home'));
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

it('can be turned off with AUTH_LOGIN_CODE=false', function () {
    config(['businessos.auth.login_code' => false]);
    $user = codeUser();

    $this->post('/login', ['identifier' => 'owner@example.com', 'password' => 'password'])->assertRedirect(route('home'));
    $this->assertAuthenticatedAs($user);
});

it('lets only the named reviewer account in without a code, and only with the right password', function () {
    config(['businessos.auth.reviewer_email' => 'Reviewer@Example.com']);
    $reviewer = codeUser(['email' => 'reviewer@example.com']);

    $this->post('/login', ['identifier' => 'reviewer@example.com', 'password' => 'wrong-password'])->assertSessionHasErrors('identifier');
    $this->assertGuest();

    $this->post('/login', ['identifier' => 'reviewer@example.com', 'password' => 'password']);
    $this->assertAuthenticatedAs($reviewer);
    Mail::assertNothingQueued();
});

it('still asks everyone else for a code while a reviewer account is named', function () {
    config(['businessos.auth.reviewer_email' => 'reviewer@example.com']);
    codeUser();

    $this->post('/login', ['identifier' => 'owner@example.com', 'password' => 'password'])->assertRedirect(route('login.code'));
    $this->assertGuest();
});

it('asks the reviewer account for a code again once the setting is empty', function () {
    config(['businessos.auth.reviewer_email' => '']);
    codeUser(['email' => 'reviewer@example.com']);

    $this->post('/login', ['identifier' => 'reviewer@example.com', 'password' => 'password'])->assertRedirect(route('login.code'));
    $this->assertGuest();
});
