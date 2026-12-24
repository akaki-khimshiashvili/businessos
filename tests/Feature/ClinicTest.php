<?php

use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\KnowledgeEntry;
use App\Models\Service;
use App\Models\Shop;
use App\Models\TimeOff;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return array{0: User, 1: Shop}
 */
function ownerWithClinic(): array
{
    $shop = Shop::factory()->clinic()->create();

    return [User::factory()->owner($shop)->create(), $shop];
}

it('lets a new clinic sign up in production, confirm the email and open every screen', function () {
    Mail::fake();
    $this->app->detectEnvironment(fn () => 'production');

    $this->get('/register?type=clinic')->assertInertia(fn (Assert $page) => $page->component('Auth/Register')->where('businessType', 'clinic'));

    $this->withSession(['_token' => 'csrf'])->post('/register', [
        '_token' => 'csrf', 'business_type' => 'clinic', 'name' => 'Nino Beridze', 'shop_name' => 'Smile Clinic', 'country' => 'GE', 'email' => 'nino@example.com',
        'password' => 'Tbilisi-Shop-2026', 'password_confirmation' => 'Tbilisi-Shop-2026', 'terms' => '1',
    ])->assertSessionHasNoErrors()->assertRedirect(route('verification.notice'));

    User::sole()->forceFill(['email_verified_at' => now()])->save();
    $this->actingAs(User::sole()->fresh());

    $screens = [
        'calendar.index', 'doctors.index', 'services.index', 'patients.index', 'knowledge.index', 'knowledge.questions.index', 'booking.settings',
        'booking-chats.index', 'closed-days.index', 'clinic-website.index', 'clinic-website.studio', 'money.index', 'money.expenses', 'inbox.index', 'team.index', 'more',
        'settings.shop', 'settings.ai', 'settings.ai.test', 'settings.channels', 'settings.plan', 'profile-import.show', 'support.index', 'help.index', 'guide', 'account',
    ];

    // A new clinic with nothing set up yet starts at the setup guide.
    $this->get(route('home'))->assertRedirect();
    $this->followingRedirects()->get(route('home'))->assertOk();

    foreach ($screens as $screen) {
        $status = $this->get(route($screen))->status();
        expect($status)->toBe(200, "{$screen} answered {$status}");
    }
});

it('keeps a clinic out of the online shop’s screens and sends it to its calendar', function () {
    [$owner] = ownerWithClinic();
    $this->actingAs($owner);

    foreach (['orders.index', 'products.index', 'customers.index', 'sales.index', 'marketing', 'money.export'] as $route) {
        $this->get(route($route))->assertNotFound();
    }

    $this->get(route('services.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Services/Index')
        ->where('shop.businessType', 'clinic')
        ->where('can.orders', false));
    $this->get(route('knowledge.index'))->assertOk();
    $this->get(route('money.index'))->assertOk();
    $this->get(route('inbox.index'))->assertOk();
    $this->get(route('settings.shop'))->assertOk();
    $this->get('/login')->assertRedirect(route('calendar.index'));
});

it('keeps an online shop out of the clinic’s screens', function () {
    [$owner] = ownerWithShop();
    $this->actingAs($owner);

    $this->get(route('services.index'))->assertNotFound();
    $this->get(route('knowledge.index'))->assertNotFound();
});

it('lets the owner add, change, switch off and delete a service', function () {
    [$owner, $clinic] = ownerWithClinic();
    $this->actingAs($owner);
    $data = ['name' => 'Whitening', 'category' => '', 'price' => '350', 'price_from' => true, 'duration_minutes' => 60, 'is_active' => true];

    $this->post(route('services.store'), $data)->assertSessionHasNoErrors();
    $service = inShop($clinic, fn () => Service::sole());
    expect($service->price)->toBe(35000)
        ->and($service->price_from)->toBeTrue()
        ->and($service->category)->toBeNull();

    $this->put(route('services.update', $service), [...$data, 'price' => ''])->assertSessionHasNoErrors();
    $this->patch(route('services.toggle', $service), ['is_active' => false]);
    $service = inShop($clinic, fn () => $service->fresh());
    expect($service->price)->toBeNull()
        ->and($service->price_from)->toBeFalse()
        ->and($service->is_active)->toBeFalse();

    $this->delete(route('services.destroy', $service));
    expect(inShop($clinic, fn () => Service::count()))->toBe(0);
});

it('never touches another clinic’s services or knowledge', function () {
    [$owner] = ownerWithClinic();
    [, $other] = ownerWithClinic();
    [$service, $entry] = inShop($other, fn () => [Service::factory()->create(['shop_id' => $other->id]), KnowledgeEntry::factory()->create(['shop_id' => $other->id])]);
    $this->actingAs($owner);

    $this->get(route('services.index'))->assertInertia(fn (Assert $page) => $page->has('services', 0));
    $this->delete(route('services.destroy', $service->id))->assertNotFound();
    $this->delete(route('knowledge.destroy', $entry->id))->assertNotFound();
});

it('lets staff see services and knowledge but not change them', function () {
    [, $clinic] = ownerWithClinic();
    $service = inShop($clinic, fn () => Service::factory()->create(['shop_id' => $clinic->id]));
    $this->actingAs(staffOf($clinic));

    $this->get(route('services.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    $this->get(route('knowledge.index'))->assertOk();
    $this->post(route('services.store'), ['name' => 'X', 'duration_minutes' => 30])->assertForbidden();
    $this->delete(route('services.destroy', $service))->assertForbidden();
    $this->post(route('knowledge.store'), ['title' => 'X', 'body' => 'Y'])->assertForbidden();
});

it('lets the owner keep AI knowledge', function () {
    [$owner, $clinic] = ownerWithClinic();
    $this->actingAs($owner);

    $this->post(route('knowledge.store'), ['title' => 'Parking', 'body' => 'In the yard.'])->assertSessionHasNoErrors();
    $entry = inShop($clinic, fn () => KnowledgeEntry::sole());

    $this->put(route('knowledge.update', $entry), ['title' => 'Parking', 'body' => 'Behind the building.', 'is_active' => true]);
    $this->patch(route('knowledge.toggle', $entry), ['is_active' => false]);
    $entry = inShop($clinic, fn () => $entry->fresh());
    expect($entry->body)->toBe('Behind the building.')
        ->and($entry->is_active)->toBeFalse();

    $this->delete(route('knowledge.destroy', $entry));
    expect(inShop($clinic, fn () => KnowledgeEntry::count()))->toBe(0);
});

it('limits the number of knowledge entries and their active text', function () {
    [$owner, $clinic] = ownerWithClinic();
    $this->actingAs($owner);
    inShop($clinic, fn () => KnowledgeEntry::factory()->count(7)->create(['shop_id' => $clinic->id, 'body' => str_repeat('ა', 2800)]));

    $this->post(route('knowledge.store'), ['title' => 'Long', 'body' => str_repeat('ა', 500)])->assertSessionHasErrors('body');
    $this->post(route('knowledge.store'), ['title' => 'Long', 'body' => str_repeat('ა', 500), 'is_active' => false])->assertSessionHasNoErrors();

    inShop($clinic, fn () => KnowledgeEntry::factory()->count(42)->create(['shop_id' => $clinic->id, 'body' => 'x']));
    $this->post(route('knowledge.store'), ['title' => 'One more', 'body' => 'x'])->assertSessionHasErrors('title');
});

it('saves a clinic’s details without the online shop’s fields, leaving them as they were', function () {
    [$owner, $clinic] = ownerWithClinic();
    $clinic->update(['settings' => ['delivery_fee' => 500, 'payment_details' => 'TBC']]);

    $this->actingAs($owner)->put(route('settings.shop.update'), ['name' => 'New Name', 'phone' => '', 'address' => 'Main 1', 'city' => 'Tbilisi'])->assertSessionHasNoErrors();

    $clinic->refresh();
    expect($clinic->name)->toBe('New Name')
        ->and($clinic->settings['delivery_fee'])->toBe(500)
        ->and($clinic->settings['payment_details'])->toBe('TBC');
});

it('makes the demo clinic once, however often it runs', function () {
    $this->artisan('demo:clinic', ['--password' => 'Demo-Clinic-2026'])->assertSuccessful();
    $this->artisan('demo:clinic')->assertSuccessful();

    $clinic = Shop::sole();
    expect($clinic->isClinic())->toBeTrue()
        ->and($clinic->settings['ai_replies'])->toBeTrue()
        ->and(User::query()->where('email', 'clinic@businessos.test')->sole()->hasVerifiedEmail())->toBeTrue()
        ->and(inShop($clinic, fn () => Service::count()))->toBe(8)
        ->and(inShop($clinic, fn () => KnowledgeEntry::count()))->toBe(4)
        ->and(inShop($clinic, fn () => Doctor::count()))->toBe(3)
        ->and(inShop($clinic, fn () => Appointment::count()))->toBe(25)
        ->and(inShop($clinic, fn () => TimeOff::count()))->toBe(1)
        ->and($clinic->members()->count())->toBe(2);
});

it('refuses to make the demo clinic in production', function () {
    $this->app->detectEnvironment(fn () => 'production');

    $this->artisan('demo:clinic')->assertFailed();

    expect(User::count())->toBe(0);
});
