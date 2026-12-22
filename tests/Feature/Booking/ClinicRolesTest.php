<?php

use App\Enums\AppointmentStatus;
use App\Enums\ShopRole;
use App\Enums\StaffPermission;
use App\Models\ChatConversation;
use App\Models\Doctor;
use Inertia\Testing\AssertableInertia as Assert;

// --- Doctor: no chat system, only their own calendar ---

it('keeps a doctor out of every chat, customer and settings screen', function (string $method, string $route) {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);

    $this->actingAs(doctorUser($doctor))->call($method, route($route))->assertForbidden();
})->with([
    ['GET', 'inbox.index'], ['POST', 'inbox.store'], ['GET', 'inbox.import.index'], ['POST', 'saved-replies.store'],
    ['GET', 'customers.index'], ['GET', 'customers.lookup'], ['GET', 'knowledge.index'], ['GET', 'team.index'],
    ['GET', 'settings.plan'], ['GET', 'settings.channels'], ['GET', 'booking.settings'], ['GET', 'services.index'],
    ['GET', 'doctors.index'], ['POST', 'doctors.invite'], ['POST', 'services.store'],
]);

it('keeps a doctor out of a chat and out of messaging a patient', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    $conversation = inShop($shop, fn () => ChatConversation::factory()->create(['shop_id' => $shop->id]));
    $visit = clinicVisit($doctor, '2026-12-15 11:00', 30, ['chat_conversation_id' => $conversation->id]);
    $this->actingAs(doctorUser($doctor));

    $this->get(route('inbox.show', $conversation))->assertForbidden();
    $this->post(route('inbox.reply', $conversation), ['text' => 'hi'])->assertForbidden();
    $this->post(route('appointments.message', $visit), ['text' => 'hi'])->assertForbidden();
});

it('gives a doctor no chat switches, badge or chat link in what the pages are told', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);

    $this->actingAs(doctorUser($doctor))->get(route('calendar.index'))->assertInertia(fn (Assert $page) => $page
        ->where('can.chats', false)->where('can.customers', false)->where('can.manage_doctors', false)->where('openChats', null));
});

it('shows a doctor their own visits with the patient’s name, phone and notes, and no way into the chat', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    $other = clinicDoctor($shop, []);
    $mine = clinicVisit($doctor, '2026-12-15 11:00', 30, ['patient_name' => 'Nino', 'patient_phone' => '+995555123456', 'note' => 'Allergic']);
    $theirs = clinicVisit($other, '2026-12-15 12:00', 30, ['patient_name' => 'Stranger']);
    $this->actingAs(doctorUser($doctor));

    $this->getJson(route('appointments.show', $mine))->assertOk()->assertJsonPath('patientName', 'Nino')->assertJsonPath('note', 'Allergic')->assertJsonPath('chatUrl', null);
    $this->getJson(route('appointments.show', $theirs))->assertForbidden();
});

// --- Front desk: everything of the calendar and chats, doctors read-only ---

it('lets reception see the chats and the calendar of every doctor', function () {
    [, $shop, $service] = (function () {
        [$shop, $service] = publicClinic();

        return [null, $shop, $service];
    })();
    $first = clinicDoctor($shop, [$service], ['name' => 'Dr One']);
    $second = clinicDoctor($shop, [$service], ['name' => 'Dr Two']);
    clinicVisit($first, '2026-12-15 11:00', 30, ['patient_name' => 'Ana']);
    clinicVisit($second, '2026-12-15 12:00', 30, ['patient_name' => 'Beka']);
    $staff = staffOf($shop);

    $this->actingAs($staff)->get(route('inbox.index'))->assertOk();
    $this->get(route('calendar.index', ['date' => '2026-12-15']))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('can.chats', true)->has('doctors', 3)->where('myDoctorId', null));
});

it('gives reception chats, the calendar and the right to change doctors by default', function () {
    [, $shop] = bookingClinic();
    $staff = staffOf($shop);

    expect(StaffPermission::ManageDoctors->isOnByDefault())->toBeTrue();
    $this->actingAs($staff)->get(route('calendar.index'))->assertInertia(fn (Assert $page) => $page->where('can.chats', true)->where('can.manage_doctors', true));
});

it('lets reception without the doctors right read the doctors and services pages but not change anything', function () {
    [, $shop, $service] = (function () {
        [$shop, $service] = publicClinic();

        return [null, $shop, $service];
    })();
    $doctor = clinicDoctor($shop, [$service]);
    $staff = staffWith($shop, ['manage_doctors' => false]);
    $this->actingAs($staff);

    $this->get(route('doctors.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('canChange', false)->where('canManageDoctors', false)->where('canAddSelf', false));
    $this->get(route('services.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    $this->put(route('doctors.update', $doctor), ['name' => 'Hacked', 'color' => 'blue'])->assertForbidden();
    $this->post(route('doctors.invite'), ['channel' => 'email', 'email' => 'new@example.com'])->assertForbidden();
    $this->post(route('doctors.profile', $doctor), ['bio' => 'x'])->assertForbidden();
    $this->put(route('doctors.schedule', $doctor), ['uses_clinic_hours' => true])->assertForbidden();
    $this->put(route('doctors.services', $doctor), ['services' => []])->assertForbidden();
    $this->patch(route('doctors.bookings', $doctor), ['accepts_bookings' => false])->assertForbidden();
    $this->delete(route('doctors.destroy', $doctor))->assertForbidden();
    $this->post(route('services.store'), ['name' => 'X', 'duration_minutes' => 30])->assertForbidden();
    expect(inShop($shop, fn () => $doctor->fresh()->name))->toBe($doctor->name);
});

it('hides the doctors’ logins from reception', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    doctorUser($doctor);

    $this->actingAs(staffOf($shop))->get(route('doctors.index'))->assertInertia(fn (Assert $page) => $page->where('doctors.0.login.contact', null));
});

it('lets reception add time off for any doctor and close the whole clinic, like the owner', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    $this->actingAs(staffOf($shop));
    $day = ['from_date' => '2026-12-16', 'to_date' => '2026-12-16', 'reason' => 'vacation'];

    $this->post(route('time-off.store'), [...$day, 'doctor_id' => $doctor->id])->assertSessionHasNoErrors();
    $this->post(route('time-off.store'), [...$day, 'doctor_id' => null])->assertSessionHasNoErrors();
});

it('lets reception change doctors once the owner switched on Doctors and services, still not logins or deleting', function () {
    [, $shop] = bookingClinic();
    [$service] = [clinicService($shop)];
    $doctor = clinicDoctor($shop, [$service]);
    $staff = staffWith($shop, ['manage_doctors' => true]);
    $this->actingAs($staff);

    $this->get(route('doctors.index'))->assertInertia(fn (Assert $page) => $page->where('canChange', true)->where('canManageDoctors', false));
    $this->post(route('doctors.profile', $doctor), ['bio' => 'Hello', 'show_on_booking_page' => true])->assertSessionHasNoErrors();
    $this->put(route('doctors.update', $doctor), ['name' => 'Renamed', 'color' => 'blue', 'accepts_bookings' => true])->assertSessionHasNoErrors();
    $this->put(route('doctors.services', $doctor), ['services' => [['id' => $service->id, 'duration_minutes' => 20, 'note' => 'Short']]])->assertSessionHasNoErrors();
    $this->post(route('doctors.login.invite', $doctor), ['email' => 'x@example.com'])->assertForbidden();
    $this->delete(route('doctors.destroy', $doctor))->assertForbidden();
    $this->post(route('doctors.invite'), ['channel' => 'email', 'email' => 'new@example.com'])->assertForbidden();

    $fresh = inShop($shop, fn () => $doctor->fresh());
    expect($fresh->name)->toBe('Renamed')->and($fresh->bio)->toBe('Hello');
});

it('offers the Doctors and services switch to clinics only', function () {
    [$owner, $shop] = bookingClinic();
    [$shopOwner] = ownerWithShop();

    $this->actingAs($owner)->get(route('team.index'))->assertInertia(fn (Assert $page) => $page->where('permissionList', fn ($list) => collect($list)->contains('key', 'manage_doctors')));
    $this->actingAs($shopOwner)->get(route('team.index'))->assertInertia(fn (Assert $page) => $page->where('permissionList', fn ($list) => ! collect($list)->contains('key', 'manage_doctors')));
});

// --- An owner who is also a doctor ---

it('gives an owner who is a doctor the whole app plus their own schedule, profile and services', function () {
    [$service, $shop] = (function () {
        [$shop, $service] = publicClinic();

        return [$service, $shop];
    })();
    $owner = $shop->recipients(ShopRole::Owner)->first();
    $this->actingAs($owner)->post(route('doctors.me'))->assertSessionHasNoErrors();
    $mine = inShop($shop, fn () => Doctor::query()->where('user_id', $owner->id)->firstOrFail());

    $this->get(route('inbox.index'))->assertOk();
    $this->get(route('my-schedule'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('doctor.id', $mine->id)->where('doctor.isMe', true)->has('doctor.profile'));
    $this->post(route('doctors.profile', $mine), ['bio' => 'Owner and dentist', 'show_on_booking_page' => true])->assertSessionHasNoErrors();
    $this->put(route('doctors.services', $mine), ['services' => [['id' => $service->id]]])->assertSessionHasNoErrors();
    $this->get(route('calendar.index', ['mine' => 1]))->assertOk()->assertInertia(fn (Assert $page) => $page->where('myDoctorId', $mine->id)->has('doctors', 1));
    $this->get(route('calendar.index'))->assertInertia(fn (Assert $page) => $page->where('can.chats', true)->where('shop.doctorId', $mine->id));

    $this->get('/book/smile')->assertInertia(fn (Assert $page) => $page->where('doctors', fn ($doctors) => collect($doctors)->contains('name', $owner->name)));
});

// --- Doctors choosing their own services ---

it('lets a doctor choose among the clinic’s active services with their own time and note, keeping the clinic’s price', function () {
    [$shop, $service, $doctor] = publicClinic(service: ['price' => 5000]);
    $other = clinicService($shop, 30, ['name' => 'Cleaning', 'price' => 3000]);
    clinicService($shop, 30, ['name' => 'Off', 'is_active' => false]);
    $this->actingAs(doctorUser($doctor));

    $this->put(route('doctors.services', $doctor), ['services' => [
        ['id' => $service->id, 'duration_minutes' => 45, 'note' => 'With X-ray', 'price' => 9999],
        ['id' => $other->id],
    ]])->assertSessionHasNoErrors();

    $links = inShop($shop, fn () => $doctor->fresh()->services->keyBy('id'));
    expect($links->keys()->sort()->values()->all())->toBe(collect([$service->id, $other->id])->sort()->values()->all())
        ->and($links[$service->id]->pivot->duration_minutes)->toBe(45)->and($links[$service->id]->pivot->note)->toBe('With X-ray')
        ->and($links[$service->id]->pivot->price)->toBeNull()
        ->and(inShop($shop, fn () => $doctor->fresh()->priceFor($service)))->toBe(5000);
});

it('keeps a price the owner set when the doctor saves their services, unless doctors may set prices', function () {
    [$shop, $service, $doctor] = publicClinic();
    inShop($shop, fn () => $doctor->services()->updateExistingPivot($service->id, ['price' => 7000]));
    $this->actingAs(doctorUser($doctor));

    $this->put(route('doctors.services', $doctor), ['services' => [['id' => $service->id, 'price' => 100]]])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $doctor->fresh()->priceFor($service)))->toBe(7000);

    $shop->update(['settings' => [...$shop->settings, 'booking' => [...$shop->settings['booking'], 'doctors_set_prices' => true]]]);
    $this->put(route('doctors.services', $doctor), ['services' => [['id' => $service->id, 'price' => 8500]]])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $doctor->fresh()->priceFor($service)))->toBe(8500);
});

it('lets the owner turn the doctors-set-prices switch on in the booking settings', function () {
    [$owner, $shop] = bookingClinic();

    $this->actingAs($owner)->put(route('booking.settings.update'), ['doctors_set_prices' => true])->assertSessionHasNoErrors();
    $this->get(route('booking.settings'))->assertInertia(fn (Assert $page) => $page->where('rules.doctors_set_prices', true));
});

it('keeps a doctor away from other doctors, inactive services and other clinics’ services', function () {
    [$shop, $service, $doctor] = publicClinic();
    $colleague = clinicDoctor($shop, [$service]);
    $off = clinicService($shop, 30, ['is_active' => false]);
    [, $stranger] = bookingClinic();
    $foreign = clinicService($stranger);
    $this->actingAs(doctorUser($doctor));

    $this->put(route('doctors.services', $colleague), ['services' => []])->assertForbidden();
    $this->put(route('doctors.services', $doctor), ['services' => [['id' => $off->id]]])->assertSessionHasErrors('services');
    $this->put(route('doctors.services', $doctor), ['services' => [['id' => $foreign->id]]])->assertSessionHasErrors('services.0.id');
    $this->put(route('doctors.services', $doctor), ['services' => [['id' => $service->id, 'duration_minutes' => 7]]])->assertSessionHasErrors('services.0.duration_minutes');
    $this->post(route('services.store'), ['name' => 'Mine', 'duration_minutes' => 30])->assertForbidden();
    $this->delete(route('services.destroy', $service))->assertForbidden();
    expect(inShop($shop, fn () => $colleague->services()->count()))->toBe(1);
});

it('keeps a switched-off service linked when a doctor saves their services', function () {
    [$shop, $service, $doctor] = publicClinic();
    $off = clinicService($shop, 30, ['is_active' => false]);
    inShop($shop, fn () => $doctor->services()->attach($off->id));
    $this->actingAs(doctorUser($doctor));

    $this->put(route('doctors.services', $doctor), ['services' => [['id' => $service->id]]])->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => $doctor->fresh()->services->pluck('id')->sort()->values()->all()))->toBe(collect([$service->id, $off->id])->sort()->values()->all());
});

it('asks before taking away a service that has booked visits, then flags them for the clinic', function () {
    [$shop, $service, $doctor] = publicClinic();
    $visit = clinicVisit($doctor, '2026-12-16 11:00', 30, ['service_id' => $service->id]);
    $this->actingAs(doctorUser($doctor));

    $this->put(route('doctors.services', $doctor), ['services' => []])->assertSessionHasErrors('affected');
    expect(inShop($shop, fn () => $doctor->services()->count()))->toBe(1)->and(inShop($shop, fn () => $visit->fresh()->attention))->toBeNull();

    $this->put(route('doctors.services', $doctor), ['services' => [], 'confirm' => true])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $doctor->services()->count()))->toBe(0)
        ->and(inShop($shop, fn () => $visit->fresh()))->status->toBe(AppointmentStatus::Confirmed)
        ->and(inShop($shop, fn () => $visit->fresh()->attention?->value))->toBe('service_not_offered');
});

it('lets a doctor take online bookings on and off for themselves, and leaves visits already booked', function () {
    [$shop, , $doctor] = publicClinic();
    $visit = clinicVisit($doctor, '2026-12-16 11:00', 30);
    $this->actingAs(doctorUser($doctor));

    $this->patch(route('doctors.bookings', $doctor), ['accepts_bookings' => false])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $doctor->fresh()->accepts_bookings))->toBeFalse()->and(inShop($shop, fn () => $visit->fresh()->status))->toBe(AppointmentStatus::Confirmed);
    $this->get('/book/smile')->assertInertia(fn (Assert $page) => $page->has('doctors', 0));

    $this->patch(route('doctors.bookings', $doctor), ['accepts_bookings' => true])->assertSessionHasNoErrors();
    $this->get('/book/smile')->assertInertia(fn (Assert $page) => $page->has('doctors', 1));
    $this->get(route('my-schedule'))->assertInertia(fn (Assert $page) => $page->where('doctor.acceptsBookings', true)->has('clinicServices')->where('canSetPrices', false));
});

it('tells the My schedule page whether the doctor may set prices', function () {
    [$shop, , $doctor] = publicClinic(['doctors_set_prices' => true]);

    $this->actingAs(doctorUser($doctor))->get(route('my-schedule'))->assertInertia(fn (Assert $page) => $page->where('canSetPrices', true));
});

it('gives the services of a doctor to the public page with their own price once set', function () {
    [$shop, $service, $doctor] = publicClinic(['doctors_set_prices' => true], ['price' => 5000]);
    $this->actingAs(doctorUser($doctor))->put(route('doctors.services', $doctor), ['services' => [['id' => $service->id, 'price' => 6500]]])->assertSessionHasNoErrors();
    auth()->logout();

    $this->get('/book/smile')->assertInertia(fn (Assert $page) => $page->where('services.0.offers.0.price', 6500));
});

it('lets an operator with no saved switches change doctors and their hours', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    $this->actingAs(staffOf($shop));

    $this->get(route('doctors.index'))->assertInertia(fn (Assert $page) => $page->where('canChange', true));
    $this->put(route('doctors.hours', $doctor), ['hours' => []])->assertSessionHasNoErrors();
    $this->post(route('services.store'), ['name' => 'X', 'duration_minutes' => 30, 'price' => 10])->assertForbidden();
});
