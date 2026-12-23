<?php

use App\Models\Appointment;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Services\Assistant\ClinicBooking;
use App\Services\Booking\ClinicTime;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/*
| Two people in one chat, and "the later one" style answers to a list of times. Now is Monday 14 December 2026, 08:00
| (see bookingClinic); open Monday to Saturday 10:00-18:00.
*/

/**
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function groupAction(string $type, array $more = []): array
{
    return ['type' => $type, 'service' => '', 'doctor' => '', 'date' => '', 'time' => '', 'name' => '', 'phone' => '', 'visit' => 0, 'visit_for_name' => '', 'details' => '', 'also_services' => [], 'also_people' => [], 'not_before' => '', 'not_after' => '', ...$more];
}

function groupChat(Shop $shop, string $text): ChatConversation
{
    return inShop($shop, fn (): ChatConversation => ChatConversation::factory()->create([
        'shop_id' => $shop->id,
        'messages' => [['author' => 'Luka', 'fromShop' => false, 'text' => $text, 'time' => null]],
    ]));
}

/**
 * @return array<string, mixed>
 */
function groupPerform(Shop $shop, ChatConversation $chat, array $action, string $locale = 'en'): array
{
    return inShop($shop, fn (): array => app(ClinicBooking::class)->perform($action, $chat, $shop, $locale));
}

function groupVisits(Shop $shop): Collection
{
    return inShop($shop, fn () => Appointment::query()->orderBy('starts_at')->orderBy('id')->get());
}

function groupTwo(array $more = []): array
{
    return groupAction('book', [
        'service' => 'Oil change', 'date' => '2026-12-15', 'time' => '11:00', 'name' => 'Luka Beridze', 'visit_for_name' => 'Luka Beridze', 'phone' => '555 99 88 77',
        'also_people' => [['visit_for_name' => 'Sandro Kapanadze', 'service' => '', 'details' => '']], ...$more,
    ]);
}

it('books two people for the same service at the same time with two specialists, each under their own name', function () {
    [, $shop] = bookingClinic(['max_upcoming_per_patient' => 4]);
    $service = clinicService($shop, 30, ['name' => 'Oil change']);
    $first = clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $second = clinicDoctor($shop, [$service], ['name' => 'Gela']);
    $chat = groupChat($shop, 'Luka Beridze and Sandro Kapanadze both want an oil change tomorrow at 11:00, 555 99 88 77');

    $outcome = groupPerform($shop, $chat, groupTwo());
    $visits = groupVisits($shop);

    expect($visits)->toHaveCount(2)
        ->and($visits->pluck('patient_name')->all())->toEqualCanonicalizing(['Luka Beridze', 'Sandro Kapanadze'])
        ->and($visits->pluck('patient_phone')->unique())->toHaveCount(1)
        ->and($visits[0]->starts_at->equalTo($visits[1]->starts_at))->toBeTrue()
        ->and($visits->pluck('doctor_id')->unique()->values()->all())->toEqualCanonicalizing([$first->id, $second->id])
        ->and($outcome['handoff'])->toBeNull()
        ->and($outcome['reply'])->toContain('Luka Beridze is booked')->toContain('Sandro Kapanadze is booked')->toContain('11:00')
        ->and($outcome['reply'])->not->toContain('follow one another');
});

it('books two people for different services under their own names', function () {
    [, $shop] = bookingClinic(['max_upcoming_per_patient' => 4]);
    $oil = clinicService($shop, 30, ['name' => 'Oil change']);
    $tyres = clinicService($shop, 30, ['name' => 'Tyre swap']);
    clinicDoctor($shop, [$oil, $tyres], ['name' => 'Nika']);
    clinicDoctor($shop, [$oil, $tyres], ['name' => 'Gela']);
    $chat = groupChat($shop, 'Luka needs an oil change and Sandro a tyre swap tomorrow at 11:00, 555 99 88 77');

    $outcome = groupPerform($shop, $chat, groupTwo(['also_people' => [['visit_for_name' => 'Sandro Kapanadze', 'service' => 'Tyre swap', 'details' => 'Toyota Prius AB-123-CD']]]));
    $visits = groupVisits($shop);
    $luka = $visits->firstWhere('patient_name', 'Luka Beridze');
    $sandro = $visits->firstWhere('patient_name', 'Sandro Kapanadze');

    expect($visits)->toHaveCount(2)
        ->and($luka->service_name)->toBe('Oil change')
        ->and($sandro->service_name)->toBe('Tyre swap')
        ->and($sandro->note)->toBe('Toyota Prius AB-123-CD')
        ->and($luka->starts_at->equalTo($sandro->starts_at))->toBeTrue()
        ->and($outcome['reply'])->toContain('Luka Beridze is booked: Oil change')->toContain('Sandro Kapanadze is booked: Tyre swap');
});

it('books two people back to back when only one specialist is free, and says who is booked when', function () {
    [, $shop] = bookingClinic(['max_upcoming_per_patient' => 4]);
    $service = clinicService($shop, 30, ['name' => 'Oil change']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = groupChat($shop, 'Luka Beridze and Sandro Kapanadze both want an oil change tomorrow at 11:00, 555 99 88 77');

    $outcome = groupPerform($shop, $chat, groupTwo());
    $visits = groupVisits($shop);

    expect($visits)->toHaveCount(2)
        ->and($visits[0]->patient_name)->toBe('Luka Beridze')
        ->and($visits[1]->patient_name)->toBe('Sandro Kapanadze')
        ->and($visits[1]->starts_at->gte($visits[0]->ends_at))->toBeTrue()
        ->and($visits[0]->starts_at->isSameDay($visits[1]->starts_at))->toBeTrue()
        ->and($outcome['handoff'])->toBeNull()
        ->and($outcome['reply'])->toContain('Luka Beridze is booked')->toContain('at 11:00')->toContain('Sandro Kapanadze is booked')->toContain('at 11:30')->toContain('follow one another');
});

it('never stores one name for two people and asks for the missing name', function () {
    [, $shop] = bookingClinic(['max_upcoming_per_patient' => 4]);
    $service = clinicService($shop, 30, ['name' => 'Oil change']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    clinicDoctor($shop, [$service], ['name' => 'Gela']);
    $chat = groupChat($shop, 'Luka and a friend want an oil change tomorrow at 11:00, 555 99 88 77');

    $same = groupPerform($shop, $chat, groupTwo(['also_people' => [['visit_for_name' => 'luka beridze', 'service' => '', 'details' => '']]]));
    $blank = groupPerform($shop, $chat, groupTwo(['also_people' => [['visit_for_name' => '', 'service' => '', 'details' => '']]]));

    expect(groupVisits($shop))->toHaveCount(0)
        ->and($same['reply'])->toContain('full name of each person')
        ->and($blank['reply'])->toContain('full name of each person');
});

it('explains the visit limit when two people would go past it, without a handoff and without booking', function () {
    [, $shop] = bookingClinic(['max_upcoming_per_patient' => 2]);
    $service = clinicService($shop, 30, ['name' => 'Oil change']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    clinicDoctor($shop, [$service], ['name' => 'Gela']);
    $chat = groupChat($shop, 'Luka, Sandro and Zurab want an oil change tomorrow at 11:00, 555 99 88 77');

    $outcome = groupPerform($shop, $chat, groupTwo(['also_people' => [
        ['visit_for_name' => 'Sandro Kapanadze', 'service' => '', 'details' => ''],
        ['visit_for_name' => 'Zurab Kiknadze', 'service' => '', 'details' => ''],
    ]]));

    expect($outcome['handoff'])->toBeNull()
        ->and($outcome['reply'])->toContain('at most 2 people at a time')->not->toContain('already have 0')
        ->and(groupVisits($shop))->toHaveCount(0);
});

it('counts a person by phone: the second person is explained when the phone is already at the limit', function () {
    [, $shop] = bookingClinic(['max_upcoming_per_patient' => 2]);
    $service = clinicService($shop, 30, ['name' => 'Oil change']);
    $doctor = clinicDoctor($shop, [$service], ['name' => 'Nika']);
    clinicDoctor($shop, [$service], ['name' => 'Gela']);
    $phone = '+995555998877';
    clinicVisit($doctor, '2026-12-17 15:00', 30, ['patient_phone' => $phone, 'patient_name' => 'Luka Beridze', 'status' => 'confirmed']);
    $chat = groupChat($shop, 'Luka Beridze and Sandro Kapanadze both want an oil change tomorrow at 11:00, 555 99 88 77');

    $outcome = groupPerform($shop, $chat, groupTwo());

    expect($outcome['handoff'])->toBeNull()
        ->and($outcome['reply'])->toContain('Luka Beridze is booked')->toContain('2 upcoming visits at most')->toContain('Sandro Kapanadze could not be booked')
        ->and(groupVisits($shop)->where('patient_name', 'Sandro Kapanadze'))->toHaveCount(0);
});

/**
 * A chat to which the app offered these times (tomorrow, one specialist), with the patient's answer.
 *
 * @param  list<string>  $times
 * @return array{0: Shop, 1: ChatConversation, 2: array<string, mixed>}
 */
function groupOffered(array $times, string $answer): array
{
    [, $shop] = bookingClinic(['max_upcoming_per_patient' => 4]);
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    $doctor = clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = groupChat($shop, 'haircut tomorrow please');
    $chat->update(['messages' => [
        ['author' => 'Ana', 'fromShop' => true, 'text' => 'Free times: '.implode(', ', $times).'. Which one suits you?', 'time' => null],
        ['author' => 'Ana', 'fromShop' => false, 'text' => $answer.', Sandro Lee 555 99 88 77', 'time' => null],
    ]]);
    Cache::put('clinic-offer:'.$chat->id, ['service' => $service->id, 'options' => array_map(fn (string $time): array => ['date' => '2026-12-15', 'time' => $time, 'doctor' => $doctor->id, 'name' => 'Nika'], $times)], now()->addDay());

    return [$shop, $chat, groupAction('book', ['service' => 'Haircut', 'name' => 'Sandro Lee', 'phone' => '555 99 88 77'])];
}

it('resolves a slot pointer against the offered times', function (string $answer, string $locale, array $times, string $booked) {
    [$shop, $chat, $action] = groupOffered($times, $answer);

    $outcome = groupPerform($shop, $chat, $action, $locale);

    expect(groupVisits($shop))->toHaveCount(1)
        ->and(groupTimeOf($shop, groupVisits($shop)->first()))->toBe($booked)
        ->and($outcome['feedback'])->toBeNull();
})->with([
    'en the time' => ['the 11:30 one', 'en', ['11:30', '15:00'], '11:30'],
    'en the later one' => ['the later one', 'en', ['11:30', '15:00'], '15:00'],
    'en the earlier one' => ['the earlier one please', 'en', ['11:30', '15:00'], '11:30'],
    'en the second' => ['the second', 'en', ['11:30', '13:00', '15:00'], '13:00'],
    'en the last one' => ['the last one', 'en', ['11:30', '13:00', '15:00'], '15:00'],
    'ka the time' => ['ის 11:30-ზე', 'ka', ['11:30', '15:00'], '11:30'],
    'ka second' => ['მეორე', 'ka', ['11:30', '15:00'], '15:00'],
    'ka last' => ['ბოლო', 'ka', ['11:30', '13:00', '15:00'], '15:00'],
    'ru second' => ['второе', 'ru', ['11:30', '15:00'], '15:00'],
    'ru later' => ['позже', 'ru', ['11:30', '15:00'], '15:00'],
]);

function groupTimeOf(Shop $shop, Appointment $visit): string
{
    return ClinicTime::local($shop, $visit->starts_at)->format('H:i');
}

it('asks once with the short list when a pointer still fits several offered times', function () {
    [$shop, $chat, $action] = groupOffered(['11:30', '13:00', '15:00'], 'the later one');

    $outcome = groupPerform($shop, $chat, $action);

    expect(groupVisits($shop))->toHaveCount(0)
        ->and($outcome['handoff'])->toBeNull()
        ->and($outcome['reply'])->toContain('13:00')->toContain('15:00')->not->toContain('11:30')->toContain('Which one suits you');
});

it('does not pick a time for a plain yes when several were offered', function () {
    [$shop, $chat, $action] = groupOffered(['11:30', '15:00'], 'yes');

    $outcome = groupPerform($shop, $chat, $action);

    expect(groupVisits($shop))->toHaveCount(0)
        ->and($outcome['reply'])->toContain('11:30')->toContain('15:00')->toContain('Which one suits you?');
});

it('keeps the service the times were offered for when the model leaves it empty on the name and number turn', function () {
    [$shop, $chat, $action] = groupOffered(['11:30', '15:00'], 'the 11:30 one');

    $outcome = groupPerform($shop, $chat, [...$action, 'service' => '']);

    expect(groupVisits($shop))->toHaveCount(1)
        ->and(groupTimeOf($shop, groupVisits($shop)->first()))->toBe('11:30')
        ->and($outcome['feedback'])->toBeNull();
});
