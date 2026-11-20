<?php

use App\Enums\AuthEventType;
use App\Models\AuthEvent;
use App\Models\TrustedDevice;
use Illuminate\Support\Facades\DB;

it('logs out', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post('/logout')->assertRedirect(route('login'));

    $this->assertGuest();
    expect(AuthEvent::where('type', AuthEventType::Logout)->where('user_id', $owner->id)->exists())->toBeTrue();
});

it('signs out of all devices after confirming the password', function () {
    [$owner] = ownerWithShop();
    $other = staffOf(ownerWithShop()[1]);

    // Sessions on two other devices, plus one belonging to someone else.
    DB::table('sessions')->insert([
        ['id' => 'phone-session', 'user_id' => $owner->id, 'payload' => 'x', 'last_activity' => time()],
        ['id' => 'laptop-session', 'user_id' => $owner->id, 'payload' => 'x', 'last_activity' => time()],
        ['id' => 'someone-else', 'user_id' => $other->id, 'payload' => 'x', 'last_activity' => time()],
    ]);
    TrustedDevice::create(['user_id' => $owner->id, 'token_hash' => hash('sha256', 'device'), 'expires_at' => now()->addDays(30)]);
    $oldRemember = $owner->getRememberToken();

    $this->actingAs($owner)->post('/logout/all', ['password' => 'password'])->assertRedirect(route('login'));

    $this->assertGuest();
    expect(DB::table('sessions')->where('user_id', $owner->id)->count())->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $other->id)->count())->toBe(1)
        ->and(TrustedDevice::where('user_id', $owner->id)->count())->toBe(0)
        ->and($owner->fresh()->getRememberToken())->not->toBe($oldRemember)
        ->and(AuthEvent::where('type', AuthEventType::LogoutAllDevices)->exists())->toBeTrue();
});

it('refuses to sign out everywhere with a wrong password', function () {
    [$owner] = ownerWithShop();
    DB::table('sessions')->insert(['id' => 'phone-session', 'user_id' => $owner->id, 'payload' => 'x', 'last_activity' => time()]);

    $this->actingAs($owner)->post('/logout/all', ['password' => 'wrong'])->assertSessionHasErrors('password');

    $this->assertAuthenticated();
    expect(DB::table('sessions')->where('user_id', $owner->id)->count())->toBe(1);
});

it('makes an old remember-me cookie useless after signing out everywhere', function () {
    [$owner] = ownerWithShop();
    $oldToken = $owner->getRememberToken();

    $this->actingAs($owner)->post('/logout/all', ['password' => 'password']);

    expect($owner->fresh()->getRememberToken())->not->toBe($oldToken);
});
