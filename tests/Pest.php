<?php

use App\Enums\AuthCodePurpose;
use App\Enums\ConsentAnswer;
use App\Enums\ShopRole;
use App\Http\Middleware\EnsureAdmin;
use App\Mail\AuthCodeMail;
use App\Models\Appointment;
use App\Models\ChatConversation;
use App\Models\Doctor;
use App\Models\Service;
use App\Models\Shop;
use App\Models\User;
use App\Services\Assistant\ChatConsentGate;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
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

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function onwayCreatePayload(array $overrides = []): array
{
    return array_replace([
        'customer_id' => null,
        'customer' => ['name' => 'ნინო ბერიძე', 'phone' => '555 12 34 56', 'instagram_handle' => ''],
        'channel' => 'instagram',
        'items' => [['variant_id' => null, 'name' => 'სათვალე', 'qty' => 1, 'unit_price' => '30']],
        'delivery_fee' => '6',
        'discount' => '',
        'payment_type' => 'cod',
        'paid' => false,
        'courier' => 'onway',
        'city' => 'ბათუმი',
        'delivery_address' => 'ჭავჭავაძის 5',
        'note' => '',
        'confirm' => false,
        'delivery' => ['onway' => ['city_id' => 2, 'weight' => '2,5', 'brittle' => true]],
    ], $overrides);
}

/**
 * A clinic whose public booking page is on, with one service and one doctor who does it (Monday 14 Dec 2026, 08:00 in
 * Tbilisi, open Mon-Sat 10:00-18:00, see bookingClinic).
 *
 * @param  array<string, mixed>  $rules
 * @return array{0: Shop, 1: Service, 2: Doctor}
 */
function publicClinic(array $rules = [], array $service = [], array $doctor = []): array
{
    [, $shop] = bookingClinic($rules);
    $shop->update(['name' => 'Smile Clinic', 'phone' => '+995322000000', 'address' => 'Rustaveli 1', 'booking_slug' => 'smile', 'booking_page_enabled' => true]);
    $offered = clinicService($shop, 30, ['name' => 'Check-up', 'price' => 5000, ...$service]);

    return [$shop->refresh(), $offered, clinicDoctor($shop, [$offered], ['name' => 'Dr Giorgi', ...$doctor])];
}

/**
 * The hidden token a booking form was shown with, issued some seconds ago.
 */
function bookingFormToken(Service $service, int $secondsAgo = 60, ?string $nonce = null): string
{
    return Crypt::encryptString(now()->subSeconds($secondsAgo)->timestamp.'|'.$service->shop_id.'|'.($nonce ?? Str::random(16)));
}

/**
 * What the booking form sends.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function bookingPayload(Service $service, array $overrides = []): array
{
    return [
        'service_id' => $service->id,
        'doctor_id' => null,
        'date' => '2026-12-15',
        'time' => '10:00',
        'name' => 'Nino Beridze',
        'phone' => '555 12 34 56',
        'email' => null,
        'note' => null,
        'consent' => true,
        'website' => '',
        'form_token' => bookingFormToken($service),
        'idempotency_key' => Str::random(24),
        ...$overrides,
    ];
}

/**
 * Everyone who writes in this test already said yes to the AI assistant (what a clinic asks first, see ChatConsentTest).
 */
function patientsHaveAgreed(): void
{
    ChatConversation::creating(function (ChatConversation $conversation): void {
        $conversation->ai_consent = ConsentAnswer::Granted;
        $conversation->ai_consent_version = ChatConsentGate::version();
    });
}
