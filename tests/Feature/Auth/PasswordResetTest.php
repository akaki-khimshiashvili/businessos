<?php

use App\Enums\AuthEventType;
use App\Mail\PasswordResetMail;
use App\Models\AuthEvent;
use App\Models\PasswordResetToken;
use App\Models\TrustedDevice;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => Mail::fake());

function resetUser(): User
{
    [$owner] = ownerWithShop(['email' => 'owner@example.com', 'phone' => '+995599112233']);

    return $owner;
}

function emailedResetToken(): string
{
    $url = null;
    Mail::assertQueued(PasswordResetMail::class, function (PasswordResetMail $mail) use (&$url) {
        $url = $mail->url;

        return true;
    });

    return basename(parse_url($url, PHP_URL_PATH));
}

it('emails a reset link for an email address', function () {
    resetUser();

    $this->post('/forgot-password', ['identifier' => 'owner@example.com'])->assertSessionHasNoErrors();

    Mail::assertQueued(PasswordResetMail::class, fn ($mail) => $mail->hasTo('owner@example.com'));
});

it('sends nothing when a phone number is given instead of an email', function () {
    resetUser();

    $this->post('/forgot-password', ['identifier' => '599 11 22 33']);

    Mail::assertNothingQueued();
});

it('answers the same way for unknown accounts and sends nothing', function () {
    $this->post('/forgot-password', ['identifier' => 'nobody@example.com'])->assertSessionHasNoErrors()->assertRedirect();

    Mail::assertNothingQueued();
    expect(PasswordResetToken::count())->toBe(0);
});

it('stores the reset token hashed', function () {
    resetUser();
    $this->post('/forgot-password', ['identifier' => 'owner@example.com']);
    $token = emailedResetToken();

    expect(PasswordResetToken::sole()->token_hash)->toBe(hash('sha256', $token))->not->toBe($token);
});

it('resets the password with a valid link and signs out every session', function () {
    $user = resetUser();
    TrustedDevice::create(['user_id' => $user->id, 'token_hash' => hash('sha256', 'x'), 'expires_at' => now()->addDay()]);
    $oldRemember = $user->getRememberToken();

    $this->post('/forgot-password', ['identifier' => 'owner@example.com']);
    $token = emailedResetToken();

    $this->get("/reset-password/{$token}")->assertInertia(fn (Assert $page) => $page->component('Auth/ResetPassword')->where('valid', true));

    $this->post("/reset-password/{$token}", ['password' => 'New-Strong-Pass-77', 'password_confirmation' => 'New-Strong-Pass-77'])
        ->assertRedirect(route('login'));

    $user->refresh();
    expect(Hash::check('New-Strong-Pass-77', $user->password))->toBeTrue()
        ->and($user->getRememberToken())->not->toBe($oldRemember)
        ->and(TrustedDevice::where('user_id', $user->id)->count())->toBe(0)
        ->and(AuthEvent::where('type', AuthEventType::PasswordResetCompleted)->exists())->toBeTrue();
});

it('also unlocks a locked account', function () {
    $user = resetUser();
    $user->forceFill(['locked_until' => now()->addMinutes(10), 'failed_login_attempts' => 3])->save();

    $this->post('/forgot-password', ['identifier' => 'owner@example.com']);
    $this->post('/reset-password/'.emailedResetToken(), ['password' => 'New-Strong-Pass-77', 'password_confirmation' => 'New-Strong-Pass-77']);

    expect($user->fresh()->isLocked())->toBeFalse();
});

it('works only once', function () {
    resetUser();
    $this->post('/forgot-password', ['identifier' => 'owner@example.com']);
    $token = emailedResetToken();

    $this->post("/reset-password/{$token}", ['password' => 'New-Strong-Pass-77', 'password_confirmation' => 'New-Strong-Pass-77']);
    $this->post("/reset-password/{$token}", ['password' => 'Another-Pass-99x', 'password_confirmation' => 'Another-Pass-99x'])
        ->assertSessionHasErrors('password');
});

it('expires after 60 minutes', function () {
    resetUser();
    $this->post('/forgot-password', ['identifier' => 'owner@example.com']);
    $token = emailedResetToken();

    $this->travel(61)->minutes();

    $this->get("/reset-password/{$token}")->assertInertia(fn (Assert $page) => $page->where('valid', false));
    $this->post("/reset-password/{$token}", ['password' => 'New-Strong-Pass-77', 'password_confirmation' => 'New-Strong-Pass-77'])
        ->assertSessionHasErrors('password');
});

it('rejects a made-up token', function () {
    $this->post('/reset-password/'.str_repeat('z', 64), ['password' => 'New-Strong-Pass-77', 'password_confirmation' => 'New-Strong-Pass-77'])
        ->assertSessionHasErrors('password');
});

it('applies the password rules to the new password', function () {
    resetUser();
    $this->post('/forgot-password', ['identifier' => 'owner@example.com']);

    $this->post('/reset-password/'.emailedResetToken(), ['password' => 'qwerty123', 'password_confirmation' => 'qwerty123'])
        ->assertSessionHasErrors('password');
});

it('throttles reset requests', function () {
    resetUser();

    foreach (range(1, 3) as $ignored) {
        $this->post('/forgot-password', ['identifier' => 'owner@example.com'])->assertSessionHasNoErrors();
    }

    $this->post('/forgot-password', ['identifier' => 'owner@example.com'])->assertSessionHasErrors('identifier');
});

it('does not send a second email within a minute', function () {
    resetUser();

    $this->post('/forgot-password', ['identifier' => 'owner@example.com']);
    $this->post('/forgot-password', ['identifier' => 'owner@example.com']);

    Mail::assertQueuedCount(1);
});

it('limits how many reset emails one address on the network can ask for, whatever accounts it names', function () {
    foreach (range(1, 10) as $number) {
        $this->post('/forgot-password', ['identifier' => "nobody{$number}@example.com"])->assertRedirect();
    }

    $this->post('/forgot-password', ['identifier' => 'nobody11@example.com'])->assertTooManyRequests();
});
