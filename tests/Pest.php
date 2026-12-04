<?php

use App\Enums\AuthCodePurpose;
use App\Http\Middleware\EnsureAdmin;
use App\Mail\AuthCodeMail;
use App\Models\Shop;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * A verified owner with their own shop.
 *
 * @return array{0: User, 1: Shop}
 */
function ownerWithShop(array $attributes = []): array
{
    $shop = Shop::factory()->create();
    $owner = User::factory()->owner($shop)->create($attributes);

    return [$owner, $shop];
}

function staffOf(Shop $shop, array $attributes = []): User
{
    return User::factory()->staffOf($shop)->create($attributes);
}

/**
 * A staff member with the owner's switches set: the given ones changed, the rest at their defaults.
 *
 * @param  array<string, bool>  $permissions
 */
function staffWith(Shop $shop, array $permissions): User
{
    $staff = staffOf($shop);
    $staff->memberships()->where('shop_id', $shop->id)->update(['permissions' => json_encode($permissions)]);

    return $staff;
}

/**
 * The most recent emailed code of the given purpose (requires Mail::fake()).
 */
function lastEmailedCode(?AuthCodePurpose $purpose = null): string
{
    $code = null;

    Mail::assertQueued(AuthCodeMail::class, function (AuthCodeMail $mail) use (&$code, $purpose): bool {
        if ($purpose === null || $mail->purpose === $purpose) {
            $code = $mail->code;
        }

        return true;
    });

    expect($code)->not->toBeNull();

    return $code;
}

/**
 * Run a callback as if the given shop were the current one (for setting up tenant-scoped data).
 */
function inShop(Shop $shop, callable $callback): mixed
{
    return app(CurrentShop::class)->runAs($shop, $callback);
}

/**
 * Signed in to the admin console (its own guard and activity clock) as this admin.
 */
function asAdmin(User $admin): TestCase
{
    return test()->actingAs($admin, 'admin')->withSession([EnsureAdmin::LAST_ACTIVITY => now()->getTimestamp()]);
}

/**
 * A verified user with admin access to the console.
 */
function adminUser(): User
{
    $admin = User::factory()->create(['email_verified_at' => now()]);
    $admin->forceFill(['is_admin' => true])->save();

    return $admin;
}
