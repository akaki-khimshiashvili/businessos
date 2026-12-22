<?php

use App\Enums\AppointmentSource;
use App\Enums\BookingAudience;
use App\Enums\HandoffReason;
use App\Models\Appointment;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Notifications\AppointmentNotification;
use App\Services\Booking\AppointmentService;
use App\Services\Booking\AssistantBookingReport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Trusting the assistant's instant bookings: they are marked, listed with the chat behind them, counted, and a booking
| cancelled soon after raises one gentle notice a day.
*/

function assistantVisit(Shop $shop, string $at = '2026-12-16 11:00', array $attributes = [], bool $withChat = true): array
{
    $doctor = clinicDoctor($shop, [clinicService($shop)]);
    $conversation = $withChat ? inShop($shop, fn (): ChatConversation => ChatConversation::factory()->create(['shop_id' => $shop->id])) : null;
    $visit = clinicVisit($doctor, $at, 30, ['source' => AppointmentSource::Assistant, 'chat_conversation_id' => $conversation?->id, ...$attributes]);

    return [$visit, $conversation, $doctor];
}

function cancelAs(Shop $shop, Appointment $visit, BookingAudience $audience = BookingAudience::Patient): void
{
    inShop($shop, fn () => app(AppointmentService::class)->cancel($visit, $audience));
}

function madeAgo(Appointment $visit, int $hours): void
{
    DB::table('appointments')->where('id', $visit->id)->update(['created_at' => now()->subHours($hours), 'updated_at' => now()->subHours($hours)]);
}

it('marks what the assistant booked on the calendar and links the chat in the sheet', function () {
    [$owner, $shop] = bookingClinic();
    [$visit, $conversation] = assistantVisit($shop);
    clinicVisit(clinicDoctor($shop), '2026-12-16 12:00');

    $this->actingAs($owner)->get(route('calendar.index', ['date' => '2026-12-16']))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Calendar/Index')
            ->where('appointments.0.source', 'assistant')
            ->where('appointments.0.hasChat', true)
            ->where('appointments.1.source', 'staff'));

    $this->actingAs($owner)->get(route('appointments.show', $visit))
        ->assertOk()
        ->assertJsonPath('source', 'assistant')
        ->assertJsonPath('chatUrl', route('inbox.show', $conversation->id));
});

it('summarises the last seven days on the calendar for the owner, with the chat to open', function () {
    [$owner, $shop] = bookingClinic();
    [$recent, $conversation] = assistantVisit($shop);
    [$kept] = assistantVisit($shop, '2026-12-17 11:00');
    [$cancelled] = assistantVisit($shop, '2026-12-18 11:00');
    [$late] = assistantVisit($shop, '2026-12-19 11:00');
    [$old] = assistantVisit($shop, '2026-12-20 11:00');
    clinicVisit(clinicDoctor($shop), '2026-12-16 15:00');
    madeAgo($old, 24 * 8);
    madeAgo($late, 5);
    cancelAs($shop, $cancelled);
    cancelAs($shop, $late);
    inShop($shop, fn () => ChatConversation::factory()->create(['shop_id' => $shop->id, 'handoff_reason' => HandoffReason::Requested, 'handoff_at' => now()->subDay()]));
    inShop($shop, fn () => ChatConversation::factory()->create(['shop_id' => $shop->id, 'handoff_reason' => HandoffReason::Requested, 'handoff_at' => now()->subDays(9)]));

    $this->actingAs($owner)->get(route('calendar.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('assistant.days', 7)
            ->where('assistant.booked', 4)
            ->where('assistant.cancelledSoon', 1)
            ->where('assistant.cancelledSameDay', 2)
            ->where('assistant.handedToTeam', 1)
            ->has('assistant.rows', 4)
            ->where('assistant.rows.2.chatUrl', route('inbox.show', $conversation->id))
            ->where('assistant.rows.2.cancelledSoon', false));
});

it('flags a cancelled-soon row, and never shows the card to a doctor', function () {
    [$owner, $shop] = bookingClinic();
    [$visit, , $doctor] = assistantVisit($shop);
    cancelAs($shop, $visit);

    $this->actingAs($owner)->get(route('calendar.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('assistant.rows.0.cancelledSoon', true)
            ->where('assistant.rows.0.status', 'cancelled'));

    $this->actingAs(doctorUser($doctor))->get(route('calendar.index'))
        ->assertInertia(fn (Assert $page) => $page->where('assistant', null));
});

it('keeps shop A out of shop B chats and bookings', function () {
    [$ownerA, $shopA] = bookingClinic();
    [, $shopB] = bookingClinic();
    [, $chatB] = assistantVisit($shopB);
    assistantVisit($shopA, '2026-12-16 12:00', withChat: false);

    $this->actingAs($ownerA)->get(route('calendar.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('assistant.booked', 1)
            ->where('assistant.rows.0.chatUrl', null));

    $this->actingAs($ownerA)->get(route('inbox.show', $chatB->id))->assertNotFound();
});

it('hides the chat link from staff who may not open chats', function () {
    [, $shop] = bookingClinic();
    assistantVisit($shop);
    $staff = staffWith($shop, ['chats' => false]);

    $this->actingAs($staff)->get(route('calendar.index'))
        ->assertInertia(fn (Assert $page) => $page->where('assistant.rows.0.chatUrl', null));
});

it('tells the team once a day when an assistant booking is cancelled soon after', function () {
    Notification::fake();
    Cache::flush();
    [$owner, $shop] = bookingClinic();
    [$first] = assistantVisit($shop);
    [$second] = assistantVisit($shop, '2026-12-17 11:00');

    cancelAs($shop, $first);
    cancelAs($shop, $second);

    Notification::assertSentToTimes($owner, AppointmentNotification::class, 1);
    Notification::assertSentTo($owner, AppointmentNotification::class, fn (AppointmentNotification $sent): bool => $sent->toArray($owner)['event'] === 'ai_booking_cancelled_soon');

    $this->travel(1)->day();
    [$third] = assistantVisit($shop, '2026-12-18 11:00');
    cancelAs($shop, $third);

    Notification::assertSentToTimes($owner, AppointmentNotification::class, 2);
});

it('stays quiet when the assistant booking was cancelled late or was made by a person', function () {
    Notification::fake();
    Cache::flush();
    [$owner, $shop] = bookingClinic();
    [$late] = assistantVisit($shop);
    madeAgo($late, 5);
    $byStaff = clinicVisit(clinicDoctor($shop), '2026-12-17 11:00');

    cancelAs($shop, $late);
    cancelAs($shop, $byStaff);

    Notification::assertNothingSent();
});

it('shows the operator the assistant totals and rate without personal data', function () {
    [, $shopA] = bookingClinic();
    [, $shopB] = bookingClinic();
    [$one] = assistantVisit($shopA);
    assistantVisit($shopA, '2026-12-17 11:00');
    assistantVisit($shopB);
    assistantVisit($shopB, '2026-12-17 11:00');
    cancelAs($shopA, $one);

    $report = app(AssistantBookingReport::class)->acrossShops();
    expect($report)->toMatchArray(['booked' => 4, 'cancelledSoon' => 1, 'rate' => 25.0, 'days' => 7]);

    asAdmin(adminUser())->get('/admin/health')->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Health')
        ->where('assistantBookings.booked', 4)
        ->where('assistantBookings.cancelledSoon', 1)
        ->where('assistantBookings.rate', 25)
        ->missing('assistantBookings.rows'));
});
