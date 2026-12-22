<?php

use App\Enums\WebsiteTemplate;
use App\Models\Appointment;
use App\Models\ChatConversation;
use App\Models\Doctor;
use App\Models\Service;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Models\User;
use App\Services\Assistant\AppointmentsPrompt;
use App\Services\Assistant\ClinicBooking;
use App\Services\Assistant\ClinicPrompt;
use App\Services\Website\ClinicSiteBundle;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * A clinic with cleaning (45 min, 100) and treatment (45 min, 80), one doctor who does both and one who only cleans.
 *
 * @return array{Shop, User, Service, Service, Doctor, Doctor}
 */
function groupClinic(): array
{
    [$owner, $shop] = bookingClinic();
    $shop->update(['booking_slug' => 'smile', 'booking_page_enabled' => true]);
    $cleaning = clinicService($shop, 45, ['name' => 'Cleaning', 'price' => 10000]);
    $treatment = clinicService($shop, 45, ['name' => 'Treatment', 'price' => 8000]);
    $both = clinicDoctor($shop, [$cleaning, $treatment], ['name' => 'Nino']);
    $onlyCleans = clinicDoctor($shop, [$cleaning], ['name' => 'Tamar']);

    return [$shop->refresh(), $owner, $cleaning, $treatment, $both, $onlyCleans];
}

function makeGroup(Shop $shop, array $items, array $doctors, array $more = []): Service
{
    test()->post(route('services.store'), [
        'name' => 'Full care', 'price' => '150', 'duration_minutes' => 90,
        'items' => array_map(fn (Service $item): int => $item->id, $items),
        'doctors' => array_map(fn (Doctor $doctor): array => ['id' => $doctor->id], $doctors),
        ...$more,
    ])->assertSessionHasNoErrors();

    return inShop($shop, fn (): Service => Service::query()->where('name', 'Full care')->sole());
}

it('lets the owner group services and give the group to several people', function () {
    [$shop, $owner, $cleaning, $treatment, $both, $onlyCleans] = groupClinic();
    $this->actingAs($owner);

    $group = makeGroup($shop, [$treatment, $cleaning], [$both, $onlyCleans]);

    expect(inShop($shop, fn () => $group->includedNames()))->toBe(['Treatment', 'Cleaning'])
        ->and(inShop($shop, fn () => $group->doctors()->count()))->toBe(2);
    $this->get(route('services.index'))->assertInertia(fn (Assert $page) => $page
        ->where('services', fn ($services) => collect($services)->firstWhere('name', 'Full care')['items'] === [$treatment->id, $cleaning->id]));
});

it('refuses a group of one, a group inside a group and someone else’s service', function () {
    [$shop, $owner, $cleaning, $treatment, $both] = groupClinic();
    $this->actingAs($owner);
    $group = makeGroup($shop, [$cleaning, $treatment], [$both]);
    [, $stranger] = bookingClinic();
    $foreign = clinicService($stranger);
    $input = fn (array $items): array => ['name' => 'Other', 'price' => '1', 'duration_minutes' => 30, 'items' => $items];

    $this->post(route('services.store'), $input([$cleaning->id]))->assertSessionHasErrors('items');
    $this->post(route('services.store'), $input([$cleaning->id, $group->id]))->assertSessionHasErrors('items.1');
    $this->post(route('services.store'), $input([$cleaning->id, $foreign->id]))->assertSessionHasErrors('items.1');
    // A service already inside a group cannot turn into one.
    $this->put(route('services.update', $cleaning), $input([$treatment->id, $group->id]))->assertSessionHasErrors('items');
});

it('keeps groups the owner’s to make', function () {
    [$shop, , $cleaning, $treatment, $both] = groupClinic();

    $this->actingAs(doctorUser($both))->post(route('services.store'), ['name' => 'Mine', 'duration_minutes' => 30, 'items' => [$cleaning->id, $treatment->id]])->assertForbidden();
    $this->actingAs(staffOf($shop))->post(route('services.store'), ['name' => 'Mine', 'duration_minutes' => 30, 'items' => [$cleaning->id, $treatment->id]])->assertForbidden();
});

it('books a group on the booking page as one visit with one person, at its own price and length', function () {
    [$shop, $owner, $cleaning, $treatment, $both] = groupClinic();
    $this->actingAs($owner);
    $group = makeGroup($shop, [$cleaning, $treatment], [$both]);
    auth()->logout();

    $this->get('/book/smile')->assertInertia(fn (Assert $page) => $page->where('services', function ($services) use ($both): bool {
        $row = collect($services)->firstWhere('name', 'Full care');

        return $row['includes'] === ['Cleaning', 'Treatment'] && $row['price'] === 15000 && collect($row['offers'])->pluck('doctorId')->all() === [$both->id];
    }));
    $this->postJson('/book/smile/appointments', bookingPayload($group, ['doctor_id' => $both->id]))->assertCreated();

    $visit = inShop($shop, fn () => Appointment::query()->sole());
    expect($visit->doctor_id)->toBe($both->id)->and($visit->service_name)->toBe('Full care')->and($visit->price)->toBe(15000)
        ->and($visit->durationMinutes())->toBe(90);

    // The calendar shows it, one block of the whole length.
    $this->actingAs($owner)->get(route('calendar.index', ['date' => $visit->starts_at->toDateString(), 'view' => 'week']))
        ->assertInertia(fn (Assert $page) => $page->has('appointments', 1)->where('appointments.0.serviceName', 'Full care'));
});

it('takes the time of the whole group out of that person’s day', function () {
    [$shop, $owner, $cleaning, $treatment, $both] = groupClinic();
    $this->actingAs($owner);
    $group = makeGroup($shop, [$cleaning, $treatment], [$both]);
    clinicVisit($both, '2026-12-15 11:00', 30);
    auth()->logout();

    $slots = $this->getJson("/book/smile/availability?service_id={$group->id}&from=2026-12-15&to=2026-12-15")->assertOk()->json('slots.2026-12-15');
    $times = array_column($slots, 'time');

    // 90 minutes do not fit between 10:00 and the 11:00 visit, nor after 16:30 (the day ends at 18:00).
    expect($times)->not->toContain('10:00')->not->toContain('17:00')->toContain('11:30', '16:30');
});

it('tells the assistant what a group holds, in a clinic and in an appointments business', function (string $business, string $prompt) {
    [$shop, $owner, $cleaning, $treatment, $both] = groupClinic();
    $this->actingAs($owner);
    makeGroup($shop, [$cleaning, $treatment], [$both], ['sale_price' => '120']);
    $shop->update(['business_type' => $business, 'settings' => [...$shop->settings, 'appointment_kind' => 'nails']]);
    $shop = Shop::findOrFail($shop->id);

    $said = inShop($shop, fn (): string => app($prompt)->instructions($shop, true));

    expect($said)->toContain('Full care (a group, includes: Cleaning, Treatment)', '120 ₾', 'ON SALE now (regular price 150 ₾)', 'one person does all of it');
})->with([['clinic', ClinicPrompt::class], ['appointments', AppointmentsPrompt::class]]);

it('books the group when the chat asks for exactly its services together', function () {
    [$shop, $owner, $cleaning, $treatment, $both] = groupClinic();
    $this->actingAs($owner);
    makeGroup($shop, [$cleaning, $treatment], [$both]);
    $chat = inShop($shop, fn () => ChatConversation::factory()->create(['shop_id' => $shop->id, 'messages' => [['author' => 'Ana', 'fromShop' => false, 'text' => 'cleaning and treatment Tuesday 11:00, Ana Lee 555 12 34 56', 'time' => null]]]));

    $outcome = inShop($shop, fn () => app(ClinicBooking::class)->perform(['type' => 'book', 'service' => 'Treatment', 'also_services' => ['Cleaning'], 'doctor' => '', 'date' => '2026-12-15', 'time' => '11:00', 'name' => 'Ana Lee', 'phone' => '555 12 34 56', 'visit' => 0, 'not_before' => '', 'not_after' => ''], $chat, $shop, 'en'));

    $visit = inShop($shop, fn () => Appointment::query()->sole());
    expect($visit->service_name)->toBe('Full care')->and($visit->price)->toBe(15000)->and($visit->durationMinutes())->toBe(90)
        ->and($visit->doctor_id)->toBe($both->id)->and($outcome['reply'])->toContain('11:00');
});

it('shows what a group includes on the website', function () {
    [$shop, $owner, $cleaning, $treatment, $both] = groupClinic();
    $this->actingAs($owner);
    makeGroup($shop, [$cleaning, $treatment], [$both]);
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'template' => WebsiteTemplate::Clinic, 'subdomain' => 'smile-clinic']);

    expect(app(ClinicSiteBundle::class)->catalogHtml($website))->toContain('Full care', 'Cleaning, Treatment');
});

it('keeps the group when one of its services is deleted', function () {
    [$shop, $owner, $cleaning, $treatment, $both] = groupClinic();
    $this->actingAs($owner);
    $group = makeGroup($shop, [$cleaning, $treatment], [$both]);

    $this->delete(route('services.destroy', $cleaning))->assertRedirect();

    expect(inShop($shop, fn () => $group->fresh()->includedNames()))->toBe(['Treatment']);
});
