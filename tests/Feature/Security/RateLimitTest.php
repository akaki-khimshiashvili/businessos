<?php

use App\Http\Middleware\AuthorizeInertiaDevTools;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Inertia\DevTools\Http\Authorize;

beforeEach(fn () => Mail::fake());

function signUpFrom(string $ip, string $email): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->post('/register', [
        'name' => 'Nino Beridze',
        'shop_name' => 'Nino Boutique',
        'country' => 'GE',
        'email' => $email,
        'phone' => '5'.substr(str_pad((string) abs(crc32($email)), 8, '0'), 0, 8),
        'password' => 'Tbilisi-Shop-2026',
        'password_confirmation' => 'Tbilisi-Shop-2026',
        'terms' => '1',
    ]);
}

it('caps sign-ups per IP per day', function () {
    config(['throttle.register.per_minute_per_ip' => 100, 'throttle.register.per_day_per_ip' => 3]);

    foreach (range(1, 3) as $i) {
        signUpFrom('10.1.0.1', "person{$i}@example.com")->assertRedirect(route('verification.notice'));
        auth()->guard('web')->logout();
    }

    signUpFrom('10.1.0.1', 'person4@example.com')->assertSessionHasErrors(['email' => 'Too many attempts. Please try again later.']);
    expect(User::where('email', 'person4@example.com')->exists())->toBeFalse();

    // Another address is not affected.
    signUpFrom('10.1.0.2', 'person5@example.com')->assertRedirect(route('verification.notice'));
});

it('caps sign-ups per email address so nobody can mail-bomb a third party', function () {
    foreach (range(1, 3) as $ignored) {
        RateLimiter::hit('register-email:'.sha1('victim@example.com'), 3600);
    }

    $before = User::count();
    signUpFrom('10.2.0.9', 'victim@example.com')->assertSessionHasErrors(['email' => 'Too many attempts. Please try again later.']);
    expect(User::count())->toBe($before);

    signUpFrom('10.2.0.9', 'someone-else@example.com')->assertRedirect(route('verification.notice'));
});

it('throttles broadcast channel authorization', function () {
    config(['throttle.broadcast_auth_per_minute' => 3]);
    [$owner] = ownerWithShop();

    foreach (range(1, 3) as $ignored) {
        $this->actingAs($owner)->post('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => 'private-nothing'])->assertSuccessful();
    }

    $this->actingAs($owner)->post('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => 'private-nothing'])->assertStatus(429);
});

it('throttles the admin login per IP and separately from the owner login', function () {
    $admin = adminUser();

    foreach (range(1, 5) as $ignored) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.3.0.1'])->post('/admin/login', ['email' => $admin->email, 'password' => 'wrong-password']);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.3.0.1'])->post('/admin/login', ['email' => $admin->email, 'password' => 'password'])->assertStatus(429);

    // The same account from another address, and the owner login from the blocked one, still work.
    $this->withServerVariables(['REMOTE_ADDR' => '10.3.0.2'])->post('/admin/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect('/admin/login/code');
    $this->withServerVariables(['REMOTE_ADDR' => '10.3.0.1'])->post('/login', ['identifier' => $admin->email, 'password' => 'password'])->assertRedirect();
});

it('does not let wrong passwords from one address lock the admin out from another', function () {
    $admin = adminUser();
    config(['throttle.admin_login.per_minute_per_ip' => 1000, 'throttle.admin_login.per_minute_per_ip_and_account' => 1000]);

    foreach (range(1, 12) as $ignored) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.4.0.1'])->post('/admin/login', ['email' => $admin->email, 'password' => 'wrong-password']);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.4.0.1'])->post('/admin/login', ['email' => $admin->email, 'password' => 'password'])->assertSessionHasErrors('email');
    $this->withServerVariables(['REMOTE_ADDR' => '10.4.0.2'])->post('/admin/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect('/admin/login/code');
    expect($admin->fresh()->isLocked())->toBeFalse();
});

it('stops one address trying many accounts', function () {
    config(['throttle.login.ip_failures_per_15_minutes' => 6]);
    [$owner] = ownerWithShop(['email' => 'target@example.com']);

    foreach (range(1, 6) as $i) {
        RateLimiter::clear('login-ip:10.5.0.1');
        $this->withServerVariables(['REMOTE_ADDR' => '10.5.0.1'])->post('/login', ['identifier' => "nobody{$i}@example.com", 'password' => 'wrong']);
    }

    RateLimiter::clear('login-ip:10.5.0.1');
    $this->withServerVariables(['REMOTE_ADDR' => '10.5.0.1'])->post('/login', ['identifier' => $owner->email, 'password' => 'password'])->assertSessionHasErrors('identifier');
    $this->assertGuest();

    $this->withServerVariables(['REMOTE_ADDR' => '10.5.0.2'])->post('/login', ['identifier' => $owner->email, 'password' => 'password'])->assertRedirect(route('login.code'));
});

it('limits the whole web group per IP and person', function () {
    config(['throttle.web_per_minute' => 5]);

    foreach (range(1, 5) as $ignored) {
        $this->get('/privacy')->assertOk();
    }

    $this->get('/privacy')->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '10.6.0.1'])->get('/privacy')->assertOk();
});

it('denies the Inertia devtools to guests and shop owners, and allows a signed-in console admin', function () {
    $gate = app(Authorize::class);
    $next = fn () => response('recorded');
    $asking = fn (?User $user, ?string $guard = null) => tap(Request::create('/_inertia/devtools/entries'), fn (Request $request) => $request->setUserResolver(fn (?string $name = null) => $name === 'admin' ? ($guard === 'admin' ? $user : null) : ($guard === null ? $user : null)));

    expect($gate)->toBeInstanceOf(AuthorizeInertiaDevTools::class)
        ->and($gate->handle($asking(null), $next)->getStatusCode())->toBe(403)
        ->and($gate->handle($asking(ownerWithShop()[0]), $next)->getStatusCode())->toBe(403)
        ->and($gate->handle($asking(adminUser(), 'admin'), $next)->getContent())->toBe('recorded');
});

it('redacts codes and tokens in the devtools', function () {
    expect(config('inertia.devtools.redact.keys'))->toContain('code', 'otp', 'token', 'password', 'secret');
});
