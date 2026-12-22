<?php

use App\Enums\Billing\SubscriptionStatus;
use App\Enums\BusinessType;
use App\Enums\Plan;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\SubscriptionBilling;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Clinics have their own plans, priced by bookable doctors; a business only sees and buys the plans of its own type.
*/

beforeEach(function () {
    config(['businessos.billing.self_serve' => true]);
});

/**
 * @return array{0: User, 1: Shop}
 */
function clinicOwnerForPlans(array $settings = []): array
{
    $clinic = Shop::factory()->clinic()->create($settings === [] ? [] : ['settings' => $settings]);

    return [User::factory()->owner($clinic)->create(), $clinic];
}

function addDoctors(Shop $clinic, int $count, bool $active = true): void
{
    if (! Schema::hasTable('doctors')) {
        Schema::create('doctors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id');
            $table->string('name');
            $table->boolean('is_active');
        });
    }

    foreach (range(1, $count) as $number) {
        DB::table('doctors')->insert([
            'shop_id' => $clinic->id,
            'name' => "Doctor {$number}",
            'is_active' => $active,
            ...(Schema::hasColumn('doctors', 'color') ? ['color' => 'blue'] : []),
        ]);
    }
}

it('shows a clinic only the clinic plans', function () {
    [$owner] = clinicOwnerForPlans();

    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page
        ->where('current.plan', 'clinic_practice')
        ->has('plans', 4)
        ->where('plans.0.id', 'clinic_solo')
        ->where('plans.0.name', 'Solo')
        ->where('byAgreement', true)
        ->where('plans.0.byAgreement', true)
        ->where('plans.0.monthly', 0)
        ->where('plans.0.regular', null)
        ->where('plans.0.doctorSeats', 1)
        ->where('plans.0.teamSeats', 2)
        ->where('plans.0.aiReplies', 4000)
        ->where('plans.1.id', 'clinic_practice')
        ->where('plans.1.popular', true)
        ->where('plans.2.id', 'clinic_team')
        ->where('plans.3.id', 'clinic_center')
        ->where('plans.3.doctorSeats', 25)
        ->where('plans.3.teamSeats', null)
        ->where('sale', null));
});

it('keeps the two plan families apart', function () {
    [$owner, $clinic] = clinicOwnerForPlans();

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'business', 'period' => 'monthly'])->assertSessionHasErrors('plan');
    expect($clinic->fresh()->settings['plan'] ?? null)->toBeNull();

    [$shopOwner] = ownerWithShop();

    $this->actingAs($shopOwner)->put('/settings/plan', ['plan' => 'clinic_solo', 'period' => 'monthly'])->assertSessionHasErrors('plan');
    $this->get('/settings/plan')->assertInertia(fn (Assert $page) => $page
        ->has('plans', 3)
        ->where('plans.0.id', 'start')
        ->where('plans.2.id', 'pro')
        ->where('plans.2.doctorSeats', null));
});

it('does not let a clinic buy a plan itself, because the price is agreed', function () {
    [$owner, $clinic] = clinicOwnerForPlans();

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'clinic_team', 'period' => 'monthly'])->assertSessionHasNoErrors();

    expect($clinic->fresh()->settings['plan'] ?? null)->toBeNull();
});

it('never charges a clinic card and lets the plan end with its paid days', function () {
    config(['services.flitt.merchant_id' => '1549901', 'services.flitt.secret_key' => 'test']);
    Http::fake();
    [, $clinic] = clinicOwnerForPlans(['plan' => 'clinic_solo']);
    $subscription = Subscription::factory()->for($clinic)->create(['plan' => Plan::ClinicSolo, 'current_period_ends_at' => now()->subHour()]);

    expect(app(SubscriptionBilling::class)->renew($subscription))->toBeNull()
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Expired)
        ->and($subscription->monthlyValue())->toBe(0);

    Http::assertNothingSent();
});

it('gives a new clinic a trial of the Clinic plan and ignores a stored plan of the other family', function () {
    [, $clinic] = clinicOwnerForPlans();
    $clinic->startTrial();

    expect($clinic->plan())->toBe(Plan::ClinicTeam)
        ->and($clinic->doctorSeats())->toBe(10);

    $clinic->update(['settings' => ['plan' => 'pro']]);

    expect($clinic->plan())->toBe(Plan::ClinicPractice);
});

it('suggests the next plan within the same family', function () {
    expect(Plan::Pro->next())->toBeNull()
        ->and(Plan::ClinicSolo->next())->toBe(Plan::ClinicPractice)
        ->and(Plan::ClinicCenter->next())->toBeNull()
        ->and(Plan::forType(BusinessType::Shop))->toBe([Plan::Start, Plan::Business, Plan::Pro]);
});

it('limits active doctors by plan, with no limit on a custom plan or for shops', function () {
    [, $clinic] = clinicOwnerForPlans(['plan' => 'clinic_solo']);

    expect($clinic->hasFreeDoctorSeat())->toBeTrue();

    addDoctors($clinic, 2, active: false);
    addDoctors($clinic, 1);

    expect($clinic->activeDoctorCount())->toBe(1)
        ->and($clinic->hasFreeDoctorSeat())->toBeFalse();

    $clinic->update(['settings' => ['plan' => 'clinic_solo', 'ai_replies_per_month' => 9000]]);

    expect($clinic->doctorSeats())->toBeNull()
        ->and($clinic->teamSeats())->toBeNull()
        ->and(Shop::factory()->create()->doctorSeats())->toBeNull();
});

it('refuses a plan with fewer doctor seats than the clinic has doctors', function () {
    [$owner, $clinic] = clinicOwnerForPlans(['plan' => 'clinic_practice']);
    addDoctors($clinic, 2);

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'clinic_solo', 'period' => 'monthly']);

    expect($clinic->fresh()->plan())->toBe(Plan::ClinicPractice);
});

it('counts a queued smaller plan at once and lets a full clinic move up right away', function () {
    config(['services.flitt.merchant_id' => '1549901', 'services.flitt.secret_key' => 'test']);
    [, $clinic] = clinicOwnerForPlans(['plan' => 'clinic_practice']);
    app(CurrentShop::class)->set($clinic);
    $subscription = Subscription::factory()->for($clinic)->create(['plan' => Plan::ClinicPractice, 'current_period_ends_at' => now()->addDays(20)]);

    expect(app(SubscriptionBilling::class)->changeRule($clinic->fresh(), Plan::ClinicTeam)['mode'])->toBe('locked');

    addDoctors($clinic, 4);

    expect(app(SubscriptionBilling::class)->changeRule($clinic->fresh(), Plan::ClinicTeam)['mode'])->toBe('now');

    $subscription->update(['pending_plan' => Plan::ClinicSolo, 'pending_period' => 'monthly']);

    expect($clinic->fresh()->doctorSeats())->toBe(1);
});

it('does not count doctor logins or doctor invites as staff seats', function () {
    [, $clinic] = clinicOwnerForPlans();

    DB::table('shop_members')->insert(['shop_id' => $clinic->id, 'user_id' => User::factory()->create()->id, 'role' => 'doctor']);
    staffOf($clinic);

    DB::table('invites')->insert([
        'shop_id' => $clinic->id,
        'invited_by' => User::factory()->create()->id,
        'role' => 'doctor',
        'email' => 'doctor@example.com',
        'token_hash' => 'x',
        'expires_at' => now()->addDay(),
    ]);

    expect($clinic->teamSeatsTaken())->toBe(1);
});

it('tells a clinic signing up about the Clinic trial', function () {
    $this->get('/register?type=clinic')->assertInertia(fn (Assert $page) => $page
        ->where('trial.plan', 'Business')
        ->where('trial.clinicPlan', 'Clinic'));
});
