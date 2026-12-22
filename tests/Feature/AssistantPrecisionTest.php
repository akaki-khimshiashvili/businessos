<?php

use App\Models\Appointment;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Services\Assistant\ClinicBooking;

/** @return array<string, mixed> */
function precisionAction(string $type, array $more = []): array
{
    return ['type' => $type, 'service' => '', 'doctor' => '', 'date' => '', 'time' => '', 'name' => '', 'phone' => '', 'visit' => 0, 'also_services' => [], 'not_before' => '', 'not_after' => '', ...$more];
}

function precisionChat(Shop $shop, array $texts): ChatConversation
{
    return inShop($shop, fn (): ChatConversation => ChatConversation::factory()->create([
        'shop_id' => $shop->id,
        'messages' => array_map(fn (array $text): array => ['author' => 'Ana', 'fromShop' => $text[0], 'text' => $text[1], 'time' => null], $texts),
    ]));
}

it('books several services at once when the model left the name and number out of the action', function () {
    [, $shop] = bookingClinic();
    $first = clinicService($shop, 45, ['name' => 'Cleaning']);
    $second = clinicService($shop, 30, ['name' => 'Consultation']);
    clinicDoctor($shop, [$first, $second], ['name' => 'Nino']);
    $chat = precisionChat($shop, [[false, 'cleaning and consultation tomorrow 11:00, Lasha Gelashvili, 599000888']]);

    $outcome = inShop($shop, fn (): array => app(ClinicBooking::class)->perform(precisionAction('find_times', ['service' => 'Cleaning', 'also_services' => ['Consultation'], 'date' => '2026-12-15', 'time' => '11:00']), $chat, $shop, 'en'));
    $visits = inShop($shop, fn () => Appointment::query()->orderBy('starts_at')->get());

    expect($outcome['feedback'])->toBeNull()
        ->and($visits)->toHaveCount(2)
        ->and($visits[0]->patient_name)->toBe('Lasha Gelashvili')
        ->and($visits[0]->starts_at->diffInMinutes($visits[1]->ends_at))->toBe(75.0);
});

it('does not guess a name when the message has several candidates or none', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = precisionChat($shop, [[false, 'haircut tomorrow 11:00, 599000888']]);

    $outcome = inShop($shop, fn (): array => app(ClinicBooking::class)->perform(precisionAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '11:00']), $chat, $shop, 'en'));

    expect(inShop($shop, fn () => Appointment::query()->count()))->toBe(0)
        ->and($outcome['feedback'])->not->toBeNull();
});

it('gives the patient the doctor of the specialty they asked for, and a Cyrillic name as written', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Skin check']);
    clinicDoctor($shop, [$service], ['name' => 'Nino Gelashvili', 'specialty' => 'Dentist']);
    $skin = clinicDoctor($shop, [$service], ['name' => 'Mariam Kapanadze', 'specialty' => 'Dermatologist']);
    $chat = precisionChat($shop, [[false, 'Здравствуйте, хочу записаться к дерматологу завтра в 12:00'], [true, 'Свободно 12:00. Напишите имя и номер.'], [false, 'Анна Петрова, 551223344']]);

    inShop($shop, fn (): array => app(ClinicBooking::class)->perform(precisionAction('book', ['service' => 'Skin check', 'date' => '2026-12-15', 'time' => '12:00', 'name' => 'Anna Petrova', 'phone' => '551223344']), $chat, $shop, 'ru'));
    $visit = inShop($shop, fn () => Appointment::query()->sole());

    expect($visit->doctor_id)->toBe($skin->id)
        ->and($visit->patient_name)->toBe('Анна Петрова');
});
