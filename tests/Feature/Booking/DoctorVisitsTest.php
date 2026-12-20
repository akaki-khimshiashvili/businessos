<?php

use App\Models\Appointment;
use App\Models\Invite;
use App\Models\ShopMember;
use App\Notifications\AppointmentNotification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| A doctor works fully with their own visits from the start (book, move, cancel), can hand a visit to a colleague and
| sees when colleagues are free, never their patients. The owner switches each part per doctor (Team → the doctor).
*/

/** A doctor's login with the given switches saved (null: the defaults). */
function doctorWith($doctor, ?array $permissions = null)
{
    $user = doctorUser($doctor);

    if ($permissions !== null) {
        ShopMember::query()->where('user_id', $user->id)->update(['permissions' => $permissions]);
    }

    return $user;
}

it('lets a doctor move their own visit to another time, but not change the patient', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop);
    $me = clinicDoctor($shop, [$service]);
    $visit = clinicVisit($me, '2026-12-15 11:00', 30, ['patient_name' => 'Nino', 'service_id' => $service->id]);
    $this->actingAs(doctorWith($me));

    $this->put(route('appointments.update', $visit), ['doctor_id' => $me->id, 'service_id' => $service->id, 'date' => '2026-12-15', 'time' => '14:00', 'patient_name' => 'Hacked', 'note' => 'Moved'])
        ->assertSessionHasNoErrors();

    $moved = inShop($shop, fn () => Appointment::findOrFail($visit->id));
    expect($moved->starts_at->setTimezone('Asia/Tbilisi')->format('H:i'))->toBe('14:00')
        ->and($moved->patient_name)->toBe('Nino')
        ->and($moved->note)->toBe('Moved');
});

it('lets a doctor hand a visit to a colleague at once, and tells the colleague', function () {
    Notification::fake();
    [, $shop] = bookingClinic();
    $service = clinicService($shop);
    [$me, $colleague] = [clinicDoctor($shop, [$service]), clinicDoctor($shop, [$service])];
    $colleagueUser = doctorWith($colleague);
    $visit = clinicVisit($me, '2026-12-15 11:00', 30, ['service_id' => $service->id]);
    $this->actingAs(doctorWith($me));

    $this->put(route('appointments.update', $visit), ['doctor_id' => $colleague->id, 'service_id' => $service->id, 'date' => '2026-12-15', 'time' => '12:00'])
        ->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Appointment::findOrFail($visit->id))->doctor_id)->toBe($colleague->id);
    Notification::assertSentTo($colleagueUser, AppointmentNotification::class);
    // It is the colleague's visit now, not mine.
    $this->getJson(route('appointments.show', $visit))->assertForbidden();
});

it('refuses a handover to a taken time', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop);
    [$me, $colleague] = [clinicDoctor($shop, [$service]), clinicDoctor($shop, [$service])];
    $visit = clinicVisit($me, '2026-12-15 11:00', 30, ['service_id' => $service->id]);
    clinicVisit($colleague, '2026-12-15 12:00', 30);
    $this->actingAs(doctorWith($me));

    $this->put(route('appointments.update', $visit), ['doctor_id' => $colleague->id, 'service_id' => $service->id, 'date' => '2026-12-15', 'time' => '12:00'])
        ->assertSessionHasErrors('starts_at');
    expect(inShop($shop, fn () => Appointment::findOrFail($visit->id))->doctor_id)->toBe($me->id);
});

it('keeps a doctor out of a colleague’s visits', function () {
    [, $shop] = bookingClinic();
    [$me, $colleague] = [clinicDoctor($shop, []), clinicDoctor($shop, [])];
    $theirs = clinicVisit($colleague, '2026-12-15 11:00');
    $this->actingAs(doctorWith($me));

    $this->put(route('appointments.update', $theirs), ['doctor_id' => $me->id, 'date' => '2026-12-15', 'time' => '12:00'])->assertForbidden();
    $this->post(route('appointments.cancel', $theirs))->assertForbidden();
});

it('lets a doctor cancel their own visit, and not once the owner switched own visits off', function () {
    [, $shop] = bookingClinic();
    $me = clinicDoctor($shop, []);
    $visit = clinicVisit($me, '2026-12-15 11:00');
    $user = doctorWith($me);

    $this->actingAs($user)->post(route('appointments.cancel', $visit))->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => Appointment::findOrFail($visit->id))->status->value)->toBe('cancelled');

    $other = clinicVisit($me, '2026-12-16 11:00');
    ShopMember::query()->where('user_id', $user->id)->update(['permissions' => ['own_visits' => false, 'hand_over' => true]]);
    $this->post(route('appointments.cancel', $other))->assertForbidden();
});

it('needs the handover switch to give a visit to a colleague', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop);
    [$me, $colleague] = [clinicDoctor($shop, [$service]), clinicDoctor($shop, [$service])];
    $visit = clinicVisit($me, '2026-12-15 11:00', 30, ['service_id' => $service->id]);
    $this->actingAs(doctorWith($me, ['own_visits' => true, 'hand_over' => false]));

    $this->put(route('appointments.update', $visit), ['doctor_id' => $colleague->id, 'service_id' => $service->id, 'date' => '2026-12-15', 'time' => '12:00'])->assertForbidden();
    expect(inShop($shop, fn () => Appointment::findOrFail($visit->id))->doctor_id)->toBe($me->id);
});

it('shows a doctor a colleague’s free times with the handover switch, and only their own without it', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop);
    [$me, $colleague] = [clinicDoctor($shop, [$service]), clinicDoctor($shop, [$service])];
    $query = ['service_id' => $service->id, 'date' => '2026-12-15', 'doctor_id' => $colleague->id];

    $this->actingAs(doctorWith($me));
    $this->getJson(route('appointments.slots', $query))->assertOk()
        ->assertJsonPath('slots.0.doctorId', $colleague->id);

    ShopMember::query()->where('user_id', $me->user_id)->update(['permissions' => ['hand_over' => false]]);
    $this->getJson(route('appointments.slots', $query))->assertOk()
        ->assertJsonPath('slots.0.doctorId', $me->id);
});

it('books a doctor’s new visit in their own calendar only, and finds only their own patients', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop);
    [$me, $colleague] = [clinicDoctor($shop, [$service]), clinicDoctor($shop, [$service])];
    $this->actingAs(doctorWith($me));

    $this->post(route('appointments.store'), ['doctor_id' => $colleague->id, 'service_id' => $service->id, 'date' => '2026-12-15', 'time' => '11:00', 'patient_name' => 'Ana'])
        ->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Appointment::sole())->doctor_id)->toBe($me->id);
});

it('gives the owner a list of doctor switches, and saves them for one doctor', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    $user = doctorWith($doctor);
    $member = ShopMember::query()->where('user_id', $user->id)->sole();

    $this->actingAs($owner)->get(route('team.index'))->assertInertia(fn (Assert $page) => $page
        ->has('doctorPermissionList', 3)->where('doctorPermissionList.0.key', 'chats')->where('doctorPermissionList.1.key', 'own_visits')->where('doctorPermissionList.2.key', 'hand_over')
        ->where('members.1.permissions.own_visits', true)
        ->where('members.1.permissions.chats', false));

    $this->put(route('team.members.permissions', $member), ['permissions' => ['chats' => true, 'own_visits' => false, 'hand_over' => true, 'money' => true]])
        ->assertSessionHasNoErrors();

    $saved = $member->fresh()->permissionMap();
    expect($saved['chats'])->toBeTrue()->and($saved['own_visits'])->toBeFalse()->and($saved['hand_over'])->toBeTrue()->and($saved['money'])->toBeFalse();
});

it('opens the chats to a doctor only when the owner switched them on', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    $user = doctorWith($doctor);

    $this->actingAs($user)->get(route('inbox.index'))->assertForbidden();
    $this->get(route('booking-chats.index'))->assertForbidden();

    ShopMember::query()->where('user_id', $user->id)->update(['permissions' => ['chats' => true]]);
    $this->get(route('inbox.index'))->assertOk();
    $this->get(route('booking-chats.index'))->assertOk();
    $this->get(route('team.index'))->assertForbidden();
});

it('invites a doctor from the team page with the chosen add-ons, and lists only doctors without a login', function () {
    Mail::fake();
    [$owner, $shop] = bookingClinic();
    $free = clinicDoctor($shop, []);
    $linked = clinicDoctor($shop, []);
    doctorUser($linked);
    $this->actingAs($owner);

    $this->get(route('team.index'))->assertInertia(fn (Assert $page) => $page
        ->has('invitableDoctors', 1)->where('invitableDoctors.0.id', $free->id));

    $this->post(route('doctors.login.invite', $free), ['channel' => 'email', 'email' => 'new@example.com', 'permissions' => ['own_visits' => true, 'hand_over' => true, 'chats' => true]])
        ->assertSessionHasNoErrors();

    $invite = inShop($shop, fn () => Invite::query()->where('doctor_id', $free->id)->sole());
    expect($invite->permissions['chats'])->toBeTrue()->and($invite->permissions['own_visits'])->toBeTrue()->and($invite->permissions['money'])->toBeFalse();
    $this->get(route('team.index'))->assertInertia(fn (Assert $page) => $page->has('invitableDoctors', 0));
});

it('gives a doctor a home with today’s own visits, the next one picked out, and a way to book', function () {
    [, $shop] = bookingClinic();
    $me = clinicDoctor($shop, []);
    $colleague = clinicDoctor($shop, []);
    $first = clinicVisit($me, '2026-12-14 11:00', 30, ['patient_name' => 'Nino']);
    clinicVisit($me, '2026-12-14 13:00', 30, ['patient_name' => 'Ana']);
    clinicVisit($colleague, '2026-12-14 12:00', 30, ['patient_name' => 'Stranger']);
    clinicVisit($me, '2026-12-15 10:00', 30);
    $this->actingAs(doctorWith($me));

    $this->get(route('home'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Home/Doctor')
        ->where('canBook', true)
        ->has('today.visits', 2)->where('today.visits.0.patientName', 'Nino')
        ->where('today.nextId', $first->id)->where('today.left', 2)->where('today.tomorrow', 1));
    $this->get(route('calendar.index', ['new' => 1]))->assertOk();
});

it('hides the book button on a doctor’s home when own visits are switched off', function () {
    [, $shop] = bookingClinic();
    $me = clinicDoctor($shop, []);
    $this->actingAs(doctorWith($me, ['own_visits' => false, 'hand_over' => true]));

    $this->get(route('home'))->assertInertia(fn (Assert $page) => $page->where('canBook', false));
});

it('keeps a time for a doctor for ten minutes, shuts others out of it, and gives it back on release or when it runs out', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop);
    $me = clinicDoctor($shop, [$service]);
    $doctor = doctorWith($me);
    $slots = fn () => collect($this->getJson(route('appointments.slots', ['service_id' => $service->id, 'date' => '2026-12-15', 'doctor_id' => $me->id]))->json('slots'))->pluck('time')->all();

    $this->actingAs($doctor);
    expect($slots())->toContain('11:00');

    $reserved = $this->postJson(route('appointments.holds.reserve'), ['doctor_id' => $me->id, 'date' => '2026-12-15', 'time' => '11:00', 'service_id' => $service->id, 'label' => 'Nino'])->assertOk()->json();
    expect($reserved['ref'])->toStartWith('reserve:')
        ->and(CarbonImmutable::parse($reserved['expiresAt'])->diffInMinutes(now(), true))->toBeGreaterThan(9)->toBeLessThanOrEqual(10);

    // Reception cannot book it from under them.
    $this->actingAs(staffOf($shop));
    expect($slots())->not->toContain('11:00');
    $this->post(route('appointments.store'), ['doctor_id' => $me->id, 'service_id' => $service->id, 'date' => '2026-12-15', 'time' => '11:00', 'patient_name' => 'Late'])->assertSessionHasErrors('starts_at');

    // The doctor gives it back: free for everyone again.
    $this->actingAs($doctor)->postJson(route('appointments.holds.destroy'), ['ref' => $reserved['ref']])->assertOk();
    $this->actingAs(staffOf($shop));
    expect($slots())->toContain('11:00');

    // Or it simply runs out after ten minutes.
    $this->actingAs($doctor)->postJson(route('appointments.holds.reserve'), ['doctor_id' => $me->id, 'date' => '2026-12-15', 'time' => '11:00', 'service_id' => $service->id])->assertOk();
    $this->actingAs(staffOf($shop));
    expect($slots())->not->toContain('11:00');
    $this->travel(11)->minutes();
    expect($slots())->toContain('11:00');
});

it('greets a doctor once a day, after 5 am, with the number of visits today', function () {
    [, $shop] = bookingClinic();
    $me = clinicDoctor($shop, []);
    clinicVisit($me, '2026-12-14 11:00', 30);
    clinicVisit($me, '2026-12-14 13:00', 30);
    clinicVisit($me, '2026-12-15 10:00', 30);
    $this->actingAs(doctorWith($me));

    $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
        ->where('greeting.visits', 2)->where('greeting.nextTime', '11:00')->where('greeting.hour', 8));

    $this->post(route('greeting.seen'))->assertNoContent();
    $this->get(route('home'))->assertInertia(fn (Assert $page) => $page->where('greeting', null));

    $this->travelTo(CarbonImmutable::parse('2026-12-15 07:30', 'Asia/Tbilisi'));
    $this->get(route('home'))->assertInertia(fn (Assert $page) => $page->where('greeting.visits', 1));
});

it('does not greet a doctor before 5 am, nor an owner', function () {
    [$owner, $shop] = bookingClinic();
    $me = clinicDoctor($shop, []);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 03:00', 'Asia/Tbilisi'));
    $this->actingAs(doctorWith($me));

    $this->get(route('home'))->assertInertia(fn (Assert $page) => $page->where('greeting', null));

    $this->travelTo(CarbonImmutable::parse('2026-12-15 09:00', 'Asia/Tbilisi'));
    $this->actingAs($owner)->get(route('calendar.index'))->assertInertia(fn (Assert $page) => $page->where('greeting', null));
});

it('lets a doctor listen for live visit updates of their own clinic, but not another’s', function () {
    [, $shop] = bookingClinic();
    $me = clinicDoctor($shop, []);
    [, $other] = bookingClinic();
    $user = doctorWith($me);

    // The channel's own rule, as registered in routes/channels.php.
    $channels = (fn () => $this->channels)->call(Broadcast::driver());
    $mayListen = fn (int $shopId): bool => (bool) $channels['shop.{shopId}']($user, (string) $shopId);

    expect($mayListen($shop->id))->toBeTrue()->and($mayListen($other->id))->toBeFalse();
});

it('keeps a doctor’s time holds to their own calendar and visits unless they may hand visits over', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop);
    [$me, $colleague] = [clinicDoctor($shop, [$service]), clinicDoctor($shop, [$service])];
    $theirs = clinicVisit($colleague, '2026-12-15 11:00', 30);
    $this->actingAs(doctorWith($me, ['own_visits' => true, 'hand_over' => false]));
    $hold = fn (array $with) => $this->postJson(route('appointments.holds.store'), ['ref' => 'new', 'date' => '2026-12-15', 'time' => '14:00', 'service_id' => $service->id, ...$with]);

    $hold(['doctor_id' => $me->id])->assertOk();
    $hold(['doctor_id' => $colleague->id])->assertForbidden();
    $this->postJson(route('appointments.holds.reserve'), ['doctor_id' => $colleague->id, 'date' => '2026-12-15', 'time' => '14:00', 'service_id' => $service->id])->assertForbidden();
    $hold(['doctor_id' => $me->id, 'appointment_id' => $theirs->id])->assertForbidden();

    ShopMember::query()->where('user_id', $me->user_id)->update(['permissions' => ['own_visits' => true, 'hand_over' => true]]);
    $hold(['doctor_id' => $colleague->id])->assertOk();
});
