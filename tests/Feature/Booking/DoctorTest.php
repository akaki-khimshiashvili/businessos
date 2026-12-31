<?php

use App\Enums\AppointmentStatus;
use App\Enums\ShopRole;
use App\Enums\StaffPermission;
use App\Mail\InviteMail;
use App\Models\Appointment;
use App\Models\ChatConversation;
use App\Models\Doctor;
use App\Models\Invite;
use App\Models\TimeOff;
use App\Models\User;
use App\Notifications\AppointmentNotification;
use App\Notifications\NewChatNotification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

it('edits a doctor’s own times, and keeps those with appointments', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop);
    $this->actingAs($owner);

    $doctor = clinicDoctor($shop, []);
    $this->put(route('doctors.update', $doctor), ['name' => 'Dr A', 'color' => 'green', 'daily_limit' => 8, 'services' => [['id' => $service->id, 'duration_minutes' => 45]]])
        ->assertSessionHasNoErrors();
    $doctor = inShop($shop, fn () => Doctor::with('services')->sole());
    expect($doctor->durationFor($service))->toBe(45);

    $this->get(route('doctors.index'))->assertInertia(fn (Assert $page) => $page->component('Doctors/Index', false)
        ->where('doctors.0.services.0.duration', 45)
        ->where('doctors.0.login.status', 'none')
        ->where('seats.active', 1)
        ->where('canAddSelf', true));

    clinicVisit($doctor, '2026-12-15 11:00');
    $this->delete(route('doctors.destroy', $doctor))->assertSessionHasErrors('doctor');
});

it('stops at the plan’s number of doctors', function () {
    [$owner, $shop] = bookingClinic();
    foreach (range(1, (int) $shop->doctorSeats()) as $i) {
        clinicDoctor($shop, []);
    }
    $this->actingAs($owner);

    $this->post(route('doctors.invite'), ['channel' => 'email', 'email' => 'one@example.com'])->assertSessionHasErrors('plan');
    $this->post(route('doctors.me'))->assertSessionHasErrors('plan');
});

it('lets the owner be a doctor and switch to their own appointments', function () {
    [$owner, $shop] = bookingClinic();
    clinicVisit(clinicDoctor($shop, []), '2026-12-14 11:00');
    $this->actingAs($owner);

    $this->post(route('doctors.me'))->assertSessionHasNoErrors();
    $mine = inShop($shop, fn () => Doctor::query()->where('user_id', $owner->id)->sole());
    clinicVisit($mine, '2026-12-14 12:00');

    $this->get(route('calendar.index'))->assertInertia(fn (Assert $page) => $page->has('appointments', 2)->where('myDoctorId', $mine->id)->where('shop.doctorId', $mine->id));
    $this->get(route('calendar.index', ['mine' => 1]))->assertInertia(fn (Assert $page) => $page->has('appointments', 1)->has('doctors', 1));
});

it('gives a doctor a login that costs no team seat, and takes it back without losing the doctor', function () {
    Mail::fake();
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);

    $this->actingAs($owner)->post(route('doctors.login.invite', $doctor), ['channel' => 'email', 'email' => 'doc@example.com'])->assertSessionHasNoErrors();
    $invite = inShop($shop, fn () => Invite::sole());
    expect($invite->role)->toBe(ShopRole::Doctor)
        ->and($invite->doctor_id)->toBe($doctor->id)
        ->and($shop->teamSeatsTaken())->toBe(0);
    $url = Mail::queued(InviteMail::class)->sole()->url;

    auth()->logout();
    $this->get($url)->assertOk();
    $this->post($url, ['name' => 'Doc', 'email' => 'doc@example.com', 'password' => 'Tbilisi-Shop-2026', 'password_confirmation' => 'Tbilisi-Shop-2026', 'terms' => '1'])
        ->assertRedirect(route('home'));

    $user = User::query()->where('email', 'doc@example.com')->sole();
    $membership = $user->memberships()->sole();
    expect($membership->role)->toBe(ShopRole::Doctor)
        ->and(inShop($shop, fn () => $doctor->fresh()->user_id))->toBe($user->id)
        // Their own visits, handing visits over and their own finances are on from the start; chats and every shop switch are off.
        ->and(collect(StaffPermission::cases())->filter(fn (StaffPermission $permission): bool => $membership->allows($permission))->map->value->values()->all())->toBe(['own_visits', 'hand_over', 'own_money']);

    $this->actingAs($owner)->delete(route('team.members.destroy', $membership))->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => $doctor->fresh()->user_id))->toBeNull()
        ->and(inShop($shop, fn () => Doctor::count()))->toBe(1);
});

it('shows a doctor only their own calendar, and nothing else of the clinic', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop);
    [$me, $colleague] = [clinicDoctor($shop, [$service]), clinicDoctor($shop, [$service])];
    $mine = clinicVisit($me, '2026-12-14 11:00', 30, ['patient_phone' => '+995555000001']);
    $theirs = clinicVisit($colleague, '2026-12-14 12:00', 30, ['patient_phone' => '+995555000001']);
    $this->actingAs(doctorUser($me));

    $this->get(route('home'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Home/Doctor')->where('today.visits.0.id', $mine->id)->has('today.visits', 1));
    $this->get(route('calendar.index', ['appointment' => $theirs->id]))->assertInertia(fn (Assert $page) => $page
        ->has('doctors', 1)->has('appointments', 1)->where('appointments.0.id', $mine->id)
        ->where('appointments.0.price', null)
        ->where('openAppointmentId', null)->where('attention', null)->where('checklist', null)->has('services', 1)->where('services.0.price', null)
        ->where('abilities.book', true)->where('openChats', null)->where('trial', null));
    $this->getJson(route('appointments.show', $mine))->assertOk()
        ->assertJsonPath('history', [])->assertJsonPath('message', null)->assertJsonPath('chatUrl', null);
    $this->getJson(route('appointments.show', $theirs))->assertForbidden();
    $this->patch(route('appointments.status', $theirs), ['status' => 'arrived'])->assertForbidden();
    $this->patch(route('appointments.note', $theirs), ['note' => 'x'])->assertForbidden();

    foreach (['inbox.index', 'team.index', 'services.index', 'knowledge.index', 'doctors.index', 'booking.settings', 'settings.shop', 'settings.plan', 'settings.ai', 'settings.channels', 'settings.shop.export', 'support.index', 'appointments.reassignment.preview'] as $route) {
        $this->get(route($route))->assertForbidden();
    }

    $this->get(route('services.calendar', $service))->assertForbidden();
    $this->post(route('appointments.store'), [])->assertSessionHasErrors();
    $this->get(route('more'))->assertOk();
});

it('lets a doctor mark their visits, add a note and report themselves sick', function () {
    Notification::fake();
    [$owner, $shop] = bookingClinic();
    [$me, $colleague] = [clinicDoctor($shop, []), clinicDoctor($shop, [])];
    $visit = clinicVisit($me, '2026-12-14 11:00');
    $user = doctorUser($me);
    $this->actingAs($user);

    $this->patch(route('appointments.status', $visit), ['status' => 'cancelled'])->assertForbidden();
    $this->patch(route('appointments.status', $visit), ['status' => 'arrived'])->assertSessionHasNoErrors();
    $this->patch(route('appointments.note', $visit), ['note' => 'Follow up in a month'])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => Appointment::findOrFail($visit->id))->status)->toBe(AppointmentStatus::Arrived);

    $off = ['reason' => 'sick', 'from_date' => '2026-12-15', 'to_date' => '2026-12-16'];
    $this->post(route('time-off.store'), [...$off, 'doctor_id' => $colleague->id])->assertForbidden();
    $this->post(route('time-off.store'), $off)->assertForbidden();
    $this->post(route('time-off.store'), [...$off, 'doctor_id' => $me->id])->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => TimeOff::sole()->doctor_id))->toBe($me->id);
    Notification::assertSentTo($owner, AppointmentNotification::class, fn (AppointmentNotification $sent): bool => $sent->toArray($owner)['event'] === 'doctor_sick');
    Notification::assertNotSentTo($user, AppointmentNotification::class);
});

it('tells a doctor about their appointments, and never about chats', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [$service = clinicService($shop)]);
    $user = doctorUser($doctor);

    $this->actingAs($owner)->post(route('appointments.store'), [
        'doctor_id' => $doctor->id, 'service_id' => $service->id, 'date' => '2026-12-15', 'time' => '11:00', 'patient_name' => 'Ana',
    ])->assertSessionHasNoErrors();

    $notification = $user->notifications()->sole();
    expect($notification->data['event'])->toBe('new');
    $this->actingAs($user)->get(route('notifications.open', $notification->id))
        ->assertRedirect(route('calendar.index', ['date' => '2026-12-15', 'appointment' => $notification->data['appointmentId']]));

    $chat = inShop($shop, fn () => ChatConversation::factory()->create(['shop_id' => $shop->id]));
    expect((new NewChatNotification($chat, 'hi'))->via($user))->toBe([])
        ->and((new NewChatNotification($chat, 'hi'))->via($owner))->not->toBe([]);
});

it('tells the calendar when today’s work ends: the clinic’s closing time, else the last doctor’s', function () {
    // Monday, the clinic works 10:00-18:00 from Monday to Saturday.
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    $this->actingAs($owner);

    $this->get(route('calendar.index', ['date' => '2026-12-16']))->assertInertia(fn (Assert $page) => $page->where('closesAt', '18:00'));

    $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00', 'Asia/Tbilisi'));
    inShop($shop, function () use ($doctor): void {
        $doctor->hours()->where('weekday', 7)->delete();
        $doctor->hours()->create(['weekday' => 7, 'starts_at' => '11:00', 'ends_at' => '15:00']);
    });
    $this->get(route('calendar.index'))->assertInertia(fn (Assert $page) => $page->where('closesAt', '15:00'));

    inShop($shop, fn () => $doctor->hours()->where('weekday', 7)->delete());
    $this->get(route('calendar.index'))->assertInertia(fn (Assert $page) => $page->where('closesAt', null));
});
