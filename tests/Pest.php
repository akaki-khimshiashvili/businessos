<?php

use App\Enums\AuthCodePurpose;
use App\Enums\ShopRole;
use App\Http\Middleware\EnsureAdmin;
use App\Mail\AuthCodeMail;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Service;
use App\Models\Shop;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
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

/**
 * A clinic open Monday to Saturday 10:00–18:00 with its owner, and "now" fixed at Monday 14 December 2026, 08:00.
 *
 * @param  array<string, mixed>  $rules  Booking settings to change
 * @return array{0: User, 1: Shop}
 */
function bookingClinic(array $rules = []): array
{
    test()->travelTo(CarbonImmutable::parse('2026-12-14 08:00', 'Asia/Tbilisi'));

    $shop = Shop::factory()->clinic()->create(['settings' => ['booking' => [
        'hours' => array_map(fn (int $day): array => ['weekday' => $day, 'start' => '10:00', 'end' => '18:00'], range(1, 6)),
        ...$rules,
    ]]]);
    $owner = User::factory()->owner($shop)->create();

    return [$owner, $shop];
}

function clinicService(Shop $shop, int $minutes = 30, array $attributes = []): Service
{
    return inShop($shop, fn (): Service => Service::factory()->create(['shop_id' => $shop->id, 'duration_minutes' => $minutes, ...$attributes]));
}

/**
 * @param  list<Service>  $services
 * @param  array<string, mixed>  $attributes
 */
function clinicDoctor(Shop $shop, array $services = [], array $attributes = []): Doctor
{
    return inShop($shop, function () use ($shop, $services, $attributes): Doctor {
        $doctor = Doctor::factory()->create(['shop_id' => $shop->id, ...$attributes]);
        $doctor->services()->attach(array_map(fn (Service $service): int => $service->id, $services));

        return $doctor;
    });
}

/** A saved appointment at a clinic-clock time, without going through the booking checks. */
function clinicVisit(Doctor $doctor, string $at, int $minutes = 30, array $attributes = []): Appointment
{
    $start = CarbonImmutable::parse($at, 'Asia/Tbilisi')->setTimezone(config('app.timezone'));

    return inShop(Shop::findOrFail($doctor->shop_id), fn (): Appointment => Appointment::factory()->create([
        'shop_id' => $doctor->shop_id, 'doctor_id' => $doctor->id, 'starts_at' => $start, 'ends_at' => $start->addMinutes($minutes), ...$attributes,
    ]));
}

/** A doctor with their own login. */
function doctorUser(Doctor $doctor): User
{
    $user = User::factory()->create();
    Shop::findOrFail($doctor->shop_id)->addMember($user, ShopRole::Doctor);
    inShop(Shop::findOrFail($doctor->shop_id), fn () => $doctor->update(['user_id' => $user->id]));

    return $user;
}
