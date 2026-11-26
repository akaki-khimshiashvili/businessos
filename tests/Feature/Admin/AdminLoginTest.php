<?php

use App\Enums\AuthCodePurpose;
use App\Http\Middleware\EnsureAdmin;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The admin console's own sign-in: password, then an emailed code every time; a session separate from the shop app.
*/

beforeEach(function () {
    Mail::fake();
});

it('signs an admin in with password and an emailed code', function () {
    $admin = adminUser();

    $this->get('/admin/login')->assertInertia(fn (Assert $page) => $page->component('Admin/Login'));
    $this->post('/admin/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect('/admin/login/code');

    // Not signed in until the code is given.
    $this->get('/admin')->assertRedirect('/admin/login');
    $this->get('/admin/login/code')->assertInertia(fn (Assert $page) => $page->component('Admin/LoginCode')->where('email', $admin->email));

    $this->post('/admin/login/code', ['code' => '000000'])->assertSessionHasErrors('code');
    $this->post('/admin/login/code', ['code' => lastEmailedCode(AuthCodePurpose::AdminLogin)])->assertRedirect('/admin');

    expect(Auth::guard('admin')->id())->toBe($admin->id)
        ->and(Auth::guard('web')->check())->toBeFalse();
    $this->get('/admin')->assertOk();
});

it('gives non-admins the same answer as a wrong password, and sends them no code', function () {
    [$owner] = ownerWithShop();

    $this->post('/admin/login', ['email' => $owner->email, 'password' => 'password'])->assertSessionHasErrors(['email' => 'Wrong email or password.']);
    $this->post('/admin/login', ['email' => $owner->email, 'password' => 'wrong-password'])->assertSessionHasErrors(['email' => 'Wrong email or password.']);

    Mail::assertNothingQueued();
    $this->get('/admin/login/code')->assertRedirect('/admin/login');
});

it('signs the admin out after an hour without activity', function () {
    $admin = adminUser();

    $this->actingAs($admin, 'admin')->withSession([EnsureAdmin::LAST_ACTIVITY => now()->subMinutes(61)->getTimestamp()])
        ->get('/admin')->assertRedirect('/admin/login');

    expect(Auth::guard('admin')->check())->toBeFalse();
});

it('signs out of the console without signing out of the shop', function () {
    [$owner] = ownerWithShop();
    $owner->forceFill(['is_admin' => true])->save();

    $this->actingAs($owner)->actingAs($owner, 'admin')->withSession([EnsureAdmin::LAST_ACTIVITY => now()->getTimestamp()])
        ->post('/admin/logout')->assertRedirect('/admin/login');

    expect(Auth::guard('admin')->check())->toBeFalse()
        ->and(Auth::guard('web')->id())->toBe($owner->id);
});

it('stops a console session when admin access is taken away', function () {
    $admin = adminUser();
    $admin->forceFill(['is_admin' => false])->save();

    asAdmin($admin)->get('/admin')->assertRedirect('/admin/login');
});
