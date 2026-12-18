<?php

use App\Models\Shop;
use App\Services\Booking\BookingSlug;
use Inertia\Testing\AssertableInertia as Assert;

it('starts with the page off and suggests an address from the clinic’s name', function () {
    [$owner, $shop] = bookingClinic();
    $shop->update(['name' => 'ნინოს კლინიკა']);

    $this->actingAs($owner)->get(route('booking.settings'))->assertInertia(fn (Assert $page) => $page
        ->where('page.enabled', false)->where('page.slug', null)->where('page.suggestion', 'ninos-klinika')->where('page.url', null));
});

it('picks an address when the page is turned on without one', function () {
    [$owner, $shop] = bookingClinic();
    $shop->update(['name' => 'Smile Clinic']);

    $this->actingAs($owner)->put(route('booking.settings.update'), ['booking_page_enabled' => true])->assertSessionHasNoErrors();

    $fresh = $shop->fresh();
    expect($fresh->booking_slug)->toBe('smile-clinic')->and($fresh->booking_page_enabled)->toBeTrue();
});

it('falls back to clinic-<id> when the name has nothing to make an address of', function () {
    [, $shop] = bookingClinic();
    $shop->update(['name' => '!!!']);

    expect(app(BookingSlug::class)->suggest($shop))->toBe('clinic-'.$shop->id);
});

it('suggests another address when the best one is taken', function () {
    [, $shop] = bookingClinic();
    $shop->update(['name' => 'Smile']);
    Shop::factory()->clinic()->create(['booking_slug' => 'smile']);

    expect(app(BookingSlug::class)->suggest($shop))->toBe('smile-2');
});

it('saves an address and a switch, and keeps the page off until turned on', function () {
    [$owner, $shop] = bookingClinic();

    $this->actingAs($owner)->put(route('booking.settings.update'), ['booking_slug' => 'My-Clinic', 'booking_page_enabled' => false])->assertSessionHasNoErrors();
    expect($shop->fresh()->booking_slug)->toBe('my-clinic')->and($shop->fresh()->booking_page_enabled)->toBeFalse();
    $this->get('/book/my-clinic')->assertNotFound();

    $this->put(route('booking.settings.update'), ['booking_page_enabled' => true])->assertSessionHasNoErrors();
    $this->get('/book/my-clinic')->assertOk();
    $this->get(route('booking.settings'))->assertInertia(fn (Assert $page) => $page->where('page.url', url('/book/my-clinic')));
});

it('refuses addresses that are reserved, taken, too short or badly written', function (string $slug) {
    [$owner, $shop] = bookingClinic();
    Shop::factory()->clinic()->create(['booking_slug' => 'taken-one']);

    $this->actingAs($owner)->put(route('booking.settings.update'), ['booking_slug' => $slug])->assertSessionHasErrors('booking_slug');
    expect($shop->fresh()->booking_slug)->toBeNull();
})->with(['login', 'admin', 'www', 'api', 'taken-one', 'ab', str_repeat('a', 41)]);

it('lets a clinic keep its own address and checks one as it is typed', function () {
    [$owner, $shop] = bookingClinic();
    $shop->update(['booking_slug' => 'mine']);
    Shop::factory()->clinic()->create(['booking_slug' => 'theirs']);

    $this->actingAs($owner)->put(route('booking.settings.update'), ['booking_slug' => 'mine', 'days_ahead' => 10])->assertSessionHasNoErrors();
    $this->getJson(route('booking.slug', ['slug' => 'mine']))->assertJsonPath('problem', null);
    $this->getJson(route('booking.slug', ['slug' => 'theirs']))->assertJsonPath('problem', fn ($problem) => $problem !== null);
    $this->getJson(route('booking.slug', ['slug' => 'Nice Name!']))->assertJsonPath('slug', 'nice-name');
});

it('keeps the page settings away from staff and doctors', function () {
    [, $shop] = bookingClinic();

    $this->actingAs(staffOf($shop))->put(route('booking.settings.update'), ['booking_page_enabled' => true])->assertForbidden();
    $this->getJson(route('booking.slug', ['slug' => 'x']))->assertForbidden();
    expect($shop->fresh()->booking_page_enabled)->toBeFalse();
});

it('publishes a working booking page with one click', function () {
    [$owner, $shop] = bookingClinic();
    $shop->update(['name' => 'Smile Clinic']);

    $this->actingAs($owner)->post(route('booking.publish'))->assertSessionHasNoErrors();

    $fresh = $shop->fresh();
    expect($fresh->booking_slug)->toBe('smile-clinic')->and($fresh->booking_page_enabled)->toBeTrue();
});
