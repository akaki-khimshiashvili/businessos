<?php

use App\Models\Appointment;
use App\Models\BookingChat;
use App\Models\ChatConversation;
use App\Models\Doctor;
use App\Services\Booking\BookingChatKeeper;
use Illuminate\Support\Facades\Artisan;
use Inertia\Testing\AssertableInertia as Assert;

function chatVisit(): array
{
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [clinicService($shop)]);
    $conversation = inShop($shop, fn (): ChatConversation => ChatConversation::factory()->create([
        'shop_id' => $shop->id,
        'messages' => [
            ['author' => 'Nino', 'fromShop' => false, 'text' => 'მინდა ჩაწერა ხვალ', 'time' => null, 'at' => '2026-12-14T09:00:00+04:00'],
            ['author' => null, 'fromShop' => true, 'text' => 'ხვალ 11:00 თავისუფალია', 'time' => null, 'byAssistant' => true],
            ['author' => 'Nino', 'fromShop' => false, 'text' => '', 'time' => null, 'media' => [['id' => '1', 'type' => 'image', 'path' => 'x.jpg', 'mime' => 'image/jpeg']]],
        ],
    ]));
    $visit = clinicVisit($doctor, '2026-12-15 11:00', 30, ['chat_conversation_id' => $conversation->id]);

    return [$owner, $shop, $visit, $conversation];
}

it('keeps the words of the chat a visit was booked in, without photos', function () {
    [, $shop, $visit] = chatVisit();

    $kept = inShop($shop, fn () => app(BookingChatKeeper::class)->keep($visit));

    expect($kept->messages)->toHaveCount(2)
        ->and($kept->messages[1]['byAssistant'])->toBeTrue()
        ->and($kept->channel)->toBe('instagram');
});

it('keeps nothing for a visit that was not booked from a chat', function () {
    [, $shop] = bookingClinic();
    $visit = clinicVisit(clinicDoctor($shop), '2026-12-15 11:00');

    expect(inShop($shop, fn () => app(BookingChatKeeper::class)->keep($visit)))->toBeNull();
});

it('still shows the chat after it was deleted from the inbox', function () {
    [$owner, $shop, $visit, $conversation] = chatVisit();
    inShop($shop, fn () => app(BookingChatKeeper::class)->keep($visit));
    inShop($shop, fn () => $conversation->delete());

    $this->actingAs($owner)->get(route('booking-chats.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('BookingChats/Index')
            ->has('chats', 1)
            ->where('chats.0.messagesTotal', 2)
            ->where('chats.0.canReply', false));
});

it('deletes the kept chat once the visit is over', function () {
    [, $shop, $visit] = chatVisit();
    inShop($shop, fn () => app(BookingChatKeeper::class)->keep($visit));

    $this->travelTo($visit->ends_at->copy()->addDay());
    Artisan::call('model:prune', ['--model' => BookingChat::class]);
    expect(BookingChat::withoutGlobalScopes()->count())->toBe(1);

    $this->travelTo($visit->ends_at->copy()->addDays(3));
    Artisan::call('model:prune', ['--model' => BookingChat::class]);
    expect(BookingChat::withoutGlobalScopes()->count())->toBe(0)
        ->and(Appointment::withoutGlobalScopes()->count())->toBe(1);
});

it('keeps the chat when a visit is booked with a chat attached', function () {
    [$owner, $shop, , $conversation] = chatVisit();
    $doctor = inShop($shop, fn () => Doctor::query()->firstOrFail());

    $this->actingAs($owner)->post(route('appointments.store'), [
        'doctor_id' => $doctor->id, 'date' => '2026-12-16', 'time' => '12:00',
        'patient_name' => 'Nino', 'chat_conversation_id' => $conversation->id,
    ])->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => BookingChat::query()->count()))->toBe(1);
});

it('is closed to doctors', function () {
    [, $shop] = chatVisit();
    $this->actingAs(doctorUser(clinicDoctor($shop)))->get(route('booking-chats.index'))->assertForbidden();
});
