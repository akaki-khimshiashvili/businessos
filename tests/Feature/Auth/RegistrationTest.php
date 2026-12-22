<?php

use App\Enums\AuthCodePurpose;
use App\Enums\AuthEventType;
use App\Enums\BusinessType;
use App\Enums\ShopRole;
use App\Mail\AuthCodeMail;
use App\Models\AuthEvent;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => Mail::fake());

function registrationData(array $overrides = []): array
{
    return [
        'name' => 'Nino Beridze',
        'shop_name' => 'Nino Boutique',
        'country' => 'GE',
        'email' => 'Nino@Example.com',
        'phone' => '555 12 34 56',
        'password' => 'Tbilisi-Shop-2026',
        'password_confirmation' => 'Tbilisi-Shop-2026',
        'terms' => '1',
        ...$overrides,
    ];
}

it('shows the registration page', function () {
    $this->get('/register')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Auth/Register'));
});

it('creates the owner, the shop and the owner membership', function () {
    $this->post('/register', registrationData())->assertRedirect(route('verification.notice'));

    $user = User::sole();
    expect($user->email)->toBe('nino@example.com')
        ->and($user->phone)->toBe('+995555123456')
        ->and($user->hasVerifiedEmail())->toBeFalse()
        ->and($user->password)->not->toBe('Tbilisi-Shop-2026');

    $shop = Shop::sole();
    expect($shop->name)->toBe('Nino Boutique')
        ->and($shop->members()->sole()->role)->toBe(ShopRole::Owner);

    $this->assertAuthenticatedAs($user);
    expect(AuthEvent::where('type', AuthEventType::Registered)->count())->toBe(1);
});

it('sends an email code when the verification page opens and blocks the app until confirmed', function () {
    $this->post('/register', registrationData());

    $this->get('/orders')->assertRedirect(route('verification.notice'));
    $this->get('/verify-email')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Auth/VerifyCode')->where('mode', 'verify-email'));

    Mail::assertQueued(AuthCodeMail::class, fn (AuthCodeMail $mail) => $mail->hasTo('nino@example.com') && $mail->purpose === AuthCodePurpose::VerifyEmail);
});

it('rejects common passwords', function () {
    $this->post('/register', registrationData(['password' => 'password123', 'password_confirmation' => 'password123']))
        ->assertSessionHasErrors('password');

    expect(User::count())->toBe(0);
});

it('rejects passwords shorter than 8 characters', function () {
    $this->post('/register', registrationData(['password' => 'Ab1!xyz', 'password_confirmation' => 'Ab1!xyz']))
        ->assertSessionHasErrors('password');
});

it('rejects non-Georgian mobile numbers', function (string $phone) {
    $this->post('/register', registrationData(['phone' => $phone]))->assertSessionHasErrors('phone');
})->with(['322 12 34 56', '12345']);

it('rejects an email or phone that is already registered, in any format', function () {
    User::factory()->create(['email' => 'nino@example.com', 'phone' => '+995555123456']);

    $this->post('/register', registrationData(['email' => ' NINO@example.com ', 'phone' => '+995 555-12-34-56']))
        ->assertSessionHasErrors(['email', 'phone']);
});

it('requires the password confirmation to match', function () {
    $this->post('/register', registrationData(['password_confirmation' => 'something-else-123']))->assertSessionHasErrors('password');
});

it('is not available to signed-in users', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/register')->assertRedirect(route('home'));
});

it('lets anyone sign up with just an email: the phone is optional', function () {
    $this->post('/register', registrationData(['phone' => null]))->assertSessionHasNoErrors()->assertRedirect(route('verification.notice'));

    $user = User::query()->where('email', 'nino@example.com')->sole();
    expect($user->phone)->toBeNull()
        ->and(Shop::query()->sole()->phone)->toBeNull()
        ->and(Shop::query()->sole()->isOnTrial())->toBeTrue();

    $this->post('/logout');
    $this->post('/register', registrationData(['email' => 'other@example.com', 'shop_name' => 'Other', 'phone' => '']))->assertSessionHasNoErrors();
    expect(Shop::query()->count())->toBe(2);
});

it('still checks a phone number when one is given', function () {
    $this->post('/register', registrationData(['phone' => '12345']))->assertSessionHasErrors('phone');
});

it('offers clinics at sign-up outside production and preselects them from the link', function () {
    $this->get('/register?type=clinic')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('signupTypes', ['shop', 'clinic', 'appointments', 'responder'])
        ->where('businessType', 'clinic'));
});

it('registers a clinic outside production', function () {
    $this->post('/register', registrationData(['business_type' => 'clinic', 'shop_name' => 'Smile Clinic']))
        ->assertRedirect(route('verification.notice'));

    expect(Shop::sole()->business_type)->toBe(BusinessType::Clinic);
});

it('does not offer or accept clinics in production', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->get('/register?type=clinic')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('signupTypes', ['shop', 'responder'])
        ->where('businessType', 'shop'));

    $this->withSession(['_token' => 'csrf'])->post('/register', registrationData(['business_type' => 'clinic', '_token' => 'csrf']))->assertSessionHasErrors('business_type');
    expect(Shop::count())->toBe(0);
});
