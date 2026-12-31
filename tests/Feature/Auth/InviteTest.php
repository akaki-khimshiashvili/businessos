<?php

use App\Enums\ShopRole;
use App\Mail\InviteMail;
use App\Models\Invite;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\User;
use App\Services\Auth\InviteService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => Mail::fake());

it('lets the owner invite by email and mails the link', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/team/invites', ['channel' => 'email', 'email' => 'Staff@Example.com'])->assertSessionHasNoErrors();

    $invite = Invite::withoutGlobalScope(ShopScope::class)->sole();
    expect($invite->shop_id)->toBe($shop->id)->and($invite->email)->toBe('staff@example.com')->and($invite->role)->toBe(ShopRole::Staff);
    Mail::assertQueued(InviteMail::class, fn ($mail) => $mail->hasTo('staff@example.com'));
});

it('takes invites by email only', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post('/team/invites', ['channel' => 'phone', 'phone' => '577 00 11 22'])->assertSessionHasErrors(['channel', 'email']);

    expect(Invite::withoutGlobalScope(ShopScope::class)->count())->toBe(0);
});

it('does not let staff invite anyone', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    $this->actingAs($staff)->post('/team/invites', ['channel' => 'email', 'email' => 'x@example.com'])->assertForbidden();
    $this->actingAs($staff)->get('/team')->assertForbidden();
    expect(Invite::withoutGlobalScope(ShopScope::class)->count())->toBe(0);
});

it('refuses to invite someone already on the team', function () {
    [$owner, $shop] = ownerWithShop();
    staffOf($shop, ['email' => 'already@example.com']);

    $this->actingAs($owner)->post('/team/invites', ['channel' => 'email', 'email' => 'already@example.com'])->assertSessionHasErrors('email');
});

it('lets a new person create an account from an email invite (email counts as verified)', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => Invite::factory()->withToken('tok-email')->create(['shop_id' => $shop->id, 'invited_by' => $owner->id, 'email' => 'new@example.com']));

    // Opened from the email, which is the only place this link is.
    $this->get('/invite/tok-email?proof='.InviteService::emailProof('tok-email'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Invite/Accept')->where('shopName', $shop->name));

    $this->post('/invite/tok-email', [
        'name' => 'Luka',
        'email' => 'new@example.com',
        'phone' => '577 12 34 56',
        'password' => 'Staff-Pass-2026',
        'password_confirmation' => 'Staff-Pass-2026',
        'terms' => '1',
    ])->assertRedirect(route('orders.index'));

    $user = User::where('email', 'new@example.com')->sole();
    expect($user->hasVerifiedEmail())->toBeTrue()
        ->and($user->memberships()->sole()->role)->toBe(ShopRole::Staff)
        ->and($user->memberships()->sole()->shop_id)->toBe($shop->id);
    $this->assertAuthenticatedAs($user);
});

it('asks for the email code when the inviter opens their own copy of the link', function () {
    [$owner] = ownerWithShop();
    $this->actingAs($owner)->post('/team/invites', ['channel' => 'email', 'email' => 'victim@example.com'])->assertSessionHasNoErrors();
    $shown = session('inertia.flash_data.inviteUrl') ?? data_get(session()->all(), 'inviteUrl');
    $mailed = null;
    Mail::assertQueued(InviteMail::class, function (InviteMail $mail) use (&$mailed): bool {
        $mailed = $mail->url;

        return true;
    });
    $copy = strtok((string) $mailed, '?');
    expect($mailed)->toContain('proof=')->and((string) $shown)->not->toContain('proof=');
    auth()->logout();
    session()->flush();

    $this->get($copy.'?proof=guess')->assertOk();
    $this->post($copy, ['name' => 'Owner Again', 'email' => 'victim@example.com', 'phone' => '577 12 34 56', 'password' => 'Staff-Pass-2026', 'password_confirmation' => 'Staff-Pass-2026', 'terms' => '1'])
        ->assertRedirect(route('verification.notice'));

    expect(User::where('email', 'victim@example.com')->sole()->hasVerifiedEmail())->toBeFalse();
});

it('sends a phone-invite signup to email verification', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => Invite::factory()->withToken('tok-phone')->create(['shop_id' => $shop->id, 'invited_by' => $owner->id, 'email' => null, 'phone' => '+995577123456']));

    $this->post('/invite/tok-phone', [
        'name' => 'Ana',
        'email' => 'ana@example.com',
        'phone' => '577 12 34 56',
        'password' => 'Staff-Pass-2026',
        'password_confirmation' => 'Staff-Pass-2026',
        'terms' => '1',
    ])->assertRedirect(route('verification.notice'));

    expect(User::where('email', 'ana@example.com')->sole()->hasVerifiedEmail())->toBeFalse();
});

it('lets an existing signed-in user join with one tap', function () {
    [$owner, $shop] = ownerWithShop();
    [$otherOwner] = ownerWithShop();
    inShop($shop, fn () => Invite::factory()->withToken('tok-existing')->create(['shop_id' => $shop->id, 'invited_by' => $owner->id]));

    $this->actingAs($otherOwner)->post('/invite/tok-existing')->assertRedirect(route('orders.index'));

    expect($otherOwner->memberships()->where('shop_id', $shop->id)->sole()->role)->toBe(ShopRole::Staff)
        ->and(session('current_shop_id'))->toBe($shop->id);
});

it('works only once', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => Invite::factory()->withToken('tok-once')->create(['shop_id' => $shop->id, 'invited_by' => $owner->id]));
    [$first] = ownerWithShop();
    [$second] = ownerWithShop();

    $this->actingAs($first)->post('/invite/tok-once')->assertRedirect();
    $this->actingAs($second)->post('/invite/tok-once')->assertSessionHasErrors('invite');

    expect($second->memberships()->where('shop_id', $shop->id)->exists())->toBeFalse();
});

it('rejects expired and revoked invites', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, function () use ($owner, $shop): void {
        Invite::factory()->expired()->withToken('tok-expired')->create(['shop_id' => $shop->id, 'invited_by' => $owner->id]);
        Invite::factory()->withToken('tok-revoked')->create(['shop_id' => $shop->id, 'invited_by' => $owner->id])->forceFill(['revoked_at' => now()])->save();
    });

    $this->get('/invite/tok-expired')->assertInertia(fn (Assert $page) => $page->component('Invite/Invalid'));
    $this->get('/invite/tok-revoked')->assertInertia(fn (Assert $page) => $page->component('Invite/Invalid'));
    $this->get('/invite/made-up')->assertInertia(fn (Assert $page) => $page->component('Invite/Invalid'));
});

it('lets the owner cancel an invite', function () {
    [$owner, $shop] = ownerWithShop();
    $invite = inShop($shop, fn () => Invite::factory()->withToken('tok-cancel')->create(['shop_id' => $shop->id, 'invited_by' => $owner->id]));

    $this->actingAs($owner)->delete("/team/invites/{$invite->id}")->assertRedirect();

    $this->get('/invite/tok-cancel')->assertInertia(fn (Assert $page) => $page->component('Invite/Invalid'));
});

it('lets the owner remove staff but not themselves', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $staffMembership = $staff->memberships()->sole();
    $ownerMembership = $owner->memberships()->sole();

    $this->actingAs($owner)->delete("/team/members/{$ownerMembership->id}")->assertForbidden();
    $this->actingAs($owner)->delete("/team/members/{$staffMembership->id}")->assertRedirect();

    expect($staff->memberships()->count())->toBe(0);
});

it('lets Starter invite two people, counting open invites, then points to a bigger plan', function () {
    [$owner, $shop] = ownerWithShop();
    staffOf($shop);

    $this->actingAs($owner)->post('/team/invites', ['channel' => 'email', 'email' => 'second@example.com'])->assertSessionHasNoErrors();
    $this->actingAs($owner)->post('/team/invites', ['channel' => 'email', 'email' => 'third@example.com'])
        ->assertSessionHasErrors(['email' => 'Starter allows 2 people besides you. Choose a bigger plan to invite more.']);

    expect(Invite::withoutGlobalScope(ShopScope::class)->count())->toBe(1);

    $this->actingAs($owner)->get('/team')->assertInertia(fn (Assert $page) => $page
        ->where('seats', ['limit' => 2, 'taken' => 2, 'plan' => 'Starter', 'next' => ['name' => 'Business', 'limit' => 5]]));
});

it('lets Pro invite without a limit', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['plan' => 'pro']]);

    foreach (range(1, 6) as $person) {
        $this->actingAs($owner)->post('/team/invites', ['channel' => 'email', 'email' => "person{$person}@example.com"])->assertSessionHasNoErrors();
    }

    expect(Invite::withoutGlobalScope(ShopScope::class)->count())->toBe(6);
    $this->actingAs($owner)->get('/team')->assertInertia(fn (Assert $page) => $page->where('seats.limit', null)->where('seats.next', null));
});

it('lets an invited person create an account without a phone number', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => Invite::factory()->withToken('tok-nophone')->create(['shop_id' => $shop->id, 'invited_by' => $owner->id, 'email' => 'nophone@example.com']));

    $this->get('/invite/tok-nophone?proof='.InviteService::emailProof('tok-nophone'))->assertOk();
    $this->post('/invite/tok-nophone', [
        'name' => 'Luka',
        'email' => 'nophone@example.com',
        'password' => 'Staff-Pass-2026',
        'password_confirmation' => 'Staff-Pass-2026',
        'terms' => '1',
    ])->assertSessionHasNoErrors()->assertRedirect(route('orders.index'));

    expect(User::where('email', 'nophone@example.com')->sole()->phone)->toBeNull();
});

it('lets the invited doctor create their own account when the owner opens the link in the same browser', function () {
    $shop = Shop::factory()->clinic()->create();
    $owner = User::factory()->owner($shop)->create();
    inShop($shop, fn () => Invite::factory()->withToken('tok-doctor')->create(['shop_id' => $shop->id, 'invited_by' => $owner->id, 'email' => 'doctor@example.com', 'role' => ShopRole::Doctor]));

    $this->actingAs($owner)->get('/invite/tok-doctor?proof='.InviteService::emailProof('tok-doctor'))->assertInertia(fn (Assert $page) => $page->where('forAnotherEmail', true)->where('alreadyMember', true));

    $this->post('/invite/tok-doctor/switch')->assertRedirect(route('invites.show', 'tok-doctor'));
    $this->assertGuest();
    $this->get('/invite/tok-doctor')->assertInertia(fn (Assert $page) => $page->where('forAnotherEmail', false)->where('email', 'doctor@example.com')->where('auth.user', null));

    $this->post('/invite/tok-doctor', [
        'name' => 'Luka', 'email' => 'doctor@example.com', 'password' => 'Doctor-Pass-2026', 'password_confirmation' => 'Doctor-Pass-2026', 'terms' => '1',
    ])->assertSessionHasNoErrors()->assertRedirect(route('my-schedule'));

    $doctor = User::where('email', 'doctor@example.com')->sole();
    $this->assertAuthenticatedAs($doctor);
    expect(Hash::check('Doctor-Pass-2026', $doctor->password))->toBeTrue()
        ->and(Invite::withoutGlobalScope(ShopScope::class)->sole()->accepted_by)->toBe($doctor->id);

    $this->actingAs($owner)->get(route('doctors.index'))->assertInertia(fn (Assert $page) => $page->has('invitedSpecialists', 0)->has('doctors', 1));
});

it('does not ask the invited person to switch, whatever the letter case of their address', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => Invite::factory()->withToken('tok-same')->create(['shop_id' => $shop->id, 'invited_by' => $owner->id, 'email' => 'same@example.com']));

    $this->actingAs(User::factory()->create(['email' => 'Same@example.com']))->get('/invite/tok-same')
        ->assertInertia(fn (Assert $page) => $page->where('forAnotherEmail', false)->where('alreadyMember', false));
});

it('signs nobody out through a dead invite link', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post('/invite/made-up/switch')->assertRedirect(route('invites.show', 'made-up'));

    $this->assertAuthenticatedAs($owner);
});
