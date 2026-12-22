<?php

use App\Enums\ShopRole;
use App\Mail\InviteMail;
use App\Models\Doctor;
use App\Models\Invite;
use App\Models\User;
use App\Services\Auth\InviteService;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Invites a specialist by email and has them accept, the way the invite link does.
 */
function specialistJoins($test, $owner, $shop, string $email = 'spec@example.com'): User
{
    $test->actingAs($owner)->post(route('doctors.invite'), ['channel' => 'email', 'email' => $email])->assertSessionHasNoErrors();
    $invite = inShop($shop, fn () => Invite::query()->where('email', $email)->latest('id')->firstOrFail());
    $user = User::factory()->create(['email' => $email]);

    expect(app(InviteService::class)->accept($invite, $user))->toBeTrue();

    return $user;
}

it('invites a specialist and lists the invite on the Specialists page', function () {
    Mail::fake();
    [$owner, $shop] = bookingClinic();

    $this->actingAs($owner)->post(route('doctors.invite'), ['channel' => 'email', 'email' => 'spec@example.com'])->assertSessionHasNoErrors();

    $invite = inShop($shop, fn () => Invite::sole());
    expect($invite->role)->toBe(ShopRole::Doctor)->and($invite->doctor_id)->toBeNull()->and($shop->teamSeatsTaken())->toBe(0);
    Mail::assertQueued(InviteMail::class);

    $this->get(route('doctors.index'))->assertInertia(fn (Assert $page) => $page
        ->has('doctors', 0)->has('invitedSpecialists', 1)->where('invitedSpecialists.0.contact', 'spec@example.com'));
    $this->get(route('team.index'))->assertInertia(fn (Assert $page) => $page->where('invites.0.role', 'doctor'));
});

it('creates the specialist when the invite is accepted, and shows them on both lists', function () {
    Mail::fake();
    [$owner, $shop] = bookingClinic();

    $user = specialistJoins($this, $owner, $shop);

    $doctor = inShop($shop, fn () => Doctor::sole());
    expect($doctor->user_id)->toBe($user->id)->and($doctor->name)->toBe($user->name)->and($doctor->is_active)->toBeTrue();

    $this->actingAs($owner);
    $this->get(route('doctors.index'))->assertInertia(fn (Assert $page) => $page
        ->has('doctors', 1)->where('doctors.0.login.status', 'linked')->where('doctors.0.needsSetup', true)->has('invitedSpecialists', 0));
    $this->get(route('team.index'))->assertInertia(fn (Assert $page) => $page->where('members.1.role', 'doctor'));
});

it('does not make a second specialist when the same person accepts again', function () {
    Mail::fake();
    [$owner, $shop] = bookingClinic();
    $user = specialistJoins($this, $owner, $shop);
    $other = inShop($shop, fn () => Invite::factory()->create(['shop_id' => $shop->id, 'role' => ShopRole::Doctor, 'doctor_id' => null, 'expires_at' => now()->addDay()]));

    app(InviteService::class)->accept($other, $user);

    expect(inShop($shop, fn () => Doctor::query()->count()))->toBe(1);
});

it('counts open specialist invites against the plan’s doctor seats', function () {
    Mail::fake();
    [$owner, $shop] = bookingClinic();
    $shop->update(['settings' => [...($shop->settings ?? []), 'plan' => 'clinic_solo']]);
    $this->actingAs($owner);

    $this->post(route('doctors.invite'), ['channel' => 'email', 'email' => 'a@example.com'])->assertSessionHasNoErrors();
    $this->post(route('doctors.invite'), ['channel' => 'email', 'email' => 'b@example.com'])->assertSessionHasErrors('plan');
});

it('lets a specialist join switched off when the seats filled up meanwhile', function () {
    Mail::fake();
    [$owner, $shop] = bookingClinic();
    $shop->update(['settings' => [...($shop->settings ?? []), 'plan' => 'clinic_solo']]);
    $this->actingAs($owner)->post(route('doctors.invite'), ['channel' => 'email', 'email' => 'a@example.com'])->assertSessionHasNoErrors();
    clinicDoctor($shop, []);
    $invite = inShop($shop, fn () => Invite::sole());
    $user = User::factory()->create(['email' => 'a@example.com']);

    expect(app(InviteService::class)->accept($invite, $user))->toBeTrue();

    expect(inShop($shop, fn () => Doctor::query()->where('user_id', $user->id)->sole()->is_active))->toBeFalse()
        ->and($user->memberships()->sole()->role)->toBe(ShopRole::Doctor);
});

it('cancels a specialist invite', function () {
    Mail::fake();
    [$owner, $shop] = bookingClinic();
    $this->actingAs($owner)->post(route('doctors.invite'), ['channel' => 'email', 'email' => 'a@example.com'])->assertSessionHasNoErrors();
    $invite = inShop($shop, fn () => Invite::sole());

    $this->delete(route('team.invites.destroy', $invite))->assertSessionHasNoErrors();

    $this->get(route('doctors.index'))->assertInertia(fn (Assert $page) => $page->has('invitedSpecialists', 0));
});

it('never offers a specialist without services for booking', function () {
    [$shop, , $doctor] = publicClinic();
    inShop($shop, fn () => $doctor->services()->detach());

    $this->get('/book/smile')->assertInertia(fn (Assert $page) => $page->has('services', 0));
});

it('switches the specialist off when their team membership is removed', function () {
    Mail::fake();
    [$owner, $shop] = bookingClinic();
    $user = specialistJoins($this, $owner, $shop);
    $membership = $user->memberships()->sole();

    $this->actingAs($owner)->delete(route('team.members.destroy', $membership))->assertSessionHasNoErrors();

    $doctor = inShop($shop, fn () => Doctor::sole());
    expect($doctor->is_active)->toBeFalse()->and($doctor->user_id)->toBeNull();
});

it('has no way to add a doctor by hand any more', function () {
    [$owner] = bookingClinic();

    $this->actingAs($owner)->post('/doctors', ['name' => 'Dr A', 'color' => 'blue'])->assertStatus(405);
});
