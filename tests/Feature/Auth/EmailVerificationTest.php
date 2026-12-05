<?php

use App\Enums\AuthCodePurpose;
use App\Models\AuthCode;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

beforeEach(fn () => Mail::fake());

function unverifiedOwner(): User
{
    [$owner] = ownerWithShop(['email_verified_at' => null]);

    return $owner;
}

it('verifies the email with the correct code and starts a new owner on the first steps', function () {
    $user = unverifiedOwner();
    $this->actingAs($user)->get('/verify-email');

    $this->post('/verify-email', ['code' => lastEmailedCode(AuthCodePurpose::VerifyEmail)])
        ->assertRedirect(route('start'));

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    $this->get('/orders')->assertOk();
});

it('accepts the code with spaces in it', function () {
    $user = unverifiedOwner();
    $this->actingAs($user)->get('/verify-email');
    $code = lastEmailedCode();

    $this->post('/verify-email', ['code' => substr($code, 0, 3).' '.substr($code, 3)])->assertRedirect(route('start'));
});

it('rejects a wrong code', function () {
    $user = unverifiedOwner();
    $this->actingAs($user)->get('/verify-email');
    $wrong = lastEmailedCode() === '000000' ? '111111' : '000000';

    $this->post('/verify-email', ['code' => $wrong])->assertSessionHasErrors('code');
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

it('rejects an expired code', function () {
    $user = unverifiedOwner();
    $this->actingAs($user)->get('/verify-email');
    $code = lastEmailedCode();

    $this->travel(6)->minutes();

    $this->post('/verify-email', ['code' => $code])->assertSessionHasErrors('code');
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

it('kills the code after 5 wrong attempts, even if the right code comes next', function () {
    $user = unverifiedOwner();
    $this->actingAs($user)->get('/verify-email');
    $code = lastEmailedCode();
    $wrong = $code === '000000' ? '111111' : '000000';

    foreach (range(1, 5) as $ignored) {
        $this->post('/verify-email', ['code' => $wrong]);
    }

    $this->post('/verify-email', ['code' => $code])->assertSessionHasErrors('code');
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

it('stores codes hashed, never in plain text', function () {
    $user = unverifiedOwner();
    $this->actingAs($user)->get('/verify-email');
    $code = lastEmailedCode();

    $stored = AuthCode::sole();
    expect($stored->code_hash)->not->toContain($code)->and(strlen($stored->code_hash))->toBe(64);
});

it('does not send a new code on every page view', function () {
    $user = unverifiedOwner();
    $this->actingAs($user)->get('/verify-email');
    $this->get('/verify-email');
    $this->get('/verify-email');

    expect(AuthCode::count())->toBe(1);
});

it('enforces a cooldown between resends', function () {
    $user = unverifiedOwner();
    $this->actingAs($user)->get('/verify-email');

    $this->post('/verify-email/resend')->assertSessionHasErrors('code');

    $this->travel(61)->seconds();
    $this->post('/verify-email/resend')->assertSessionHasNoErrors();

    expect(AuthCode::count())->toBe(2);
});

it('caps codes at 5 per hour', function () {
    $user = unverifiedOwner();
    $this->actingAs($user)->get('/verify-email');

    foreach (range(1, 6) as $ignored) {
        $this->travel(61)->seconds();
        $this->post('/verify-email/resend');
    }

    expect(AuthCode::count())->toBe(5);
});

it('invalidates the previous code when a new one is sent', function () {
    $user = unverifiedOwner();
    $this->actingAs($user)->get('/verify-email');
    $first = lastEmailedCode();

    $this->travel(61)->seconds();
    Mail::fake();
    $this->post('/verify-email/resend');
    $second = lastEmailedCode();

    if ($first !== $second) {
        $this->post('/verify-email', ['code' => $first])->assertSessionHasErrors('code');
    }

    $this->post('/verify-email', ['code' => $second])->assertRedirect(route('start'));
});
