<?php

use App\Enums\AppointmentKind;
use App\Enums\HandoffReason;
use App\Models\Appointment;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Models\TimeOff;
use App\Services\Assistant\AppointmentsPrompt;
use App\Services\Assistant\ClinicBooking;
use App\Services\Assistant\ClinicPrompt;
use App\Services\Assistant\PatientName;
use App\Services\Booking\ClinicTime;
use App\Services\Sms\ManageLink;

/*
| The calendar part of the assistant, without Claude: what the app does with the "action" Claude fills in. Now is Monday
| 14 December 2026, 08:00 (see bookingClinic); open Monday to Saturday 10:00-18:00.
*/

/**
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function chatAction(string $type, array $more = []): array
{
    return ['type' => $type, 'service' => '', 'doctor' => '', 'date' => '', 'time' => '', 'name' => '', 'phone' => '', 'visit' => 0, 'also_services' => [], 'not_before' => '', 'not_after' => '', ...$more];
}

function chatOf(Shop $shop, string $patientText): ChatConversation
{
    return inShop($shop, fn (): ChatConversation => ChatConversation::factory()->create([
        'shop_id' => $shop->id,
        'messages' => [['author' => 'Ana', 'fromShop' => false, 'text' => $patientText, 'time' => null]],
    ]));
}

function perform(Shop $shop, ChatConversation $chat, array $action): array
{
    return inShop($shop, fn (): array => app(ClinicBooking::class)->perform($action, $chat, $shop, 'en'));
}

it('books at once when one message gives the service, the time, the name and the number', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'book me a haircut Tuesday 14:00, Sandro Lee, 555 99 88 77');

    $outcome = perform($shop, $chat, chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '14:00', 'name' => 'Sandro Lee', 'phone' => '555 99 88 77']));

    expect($outcome['feedback'])->toBeNull()
        ->and($outcome['reply'])->toContain('You are booked')->toContain('14:00')
        ->and(inShop($shop, fn () => Appointment::query()->count()))->toBe(1);
});

it('only checks the time when the number was not in the message', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'is Tuesday 14:00 free for a haircut?');

    $outcome = perform($shop, $chat, chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '14:00', 'name' => 'Sandro', 'phone' => '555 99 88 77']));

    expect($outcome['feedback'])->toContain('is free')
        ->and(inShop($shop, fn () => Appointment::query()->count()))->toBe(0);
});

it('offers times for several services that fit together before closing, and books them back to back', function () {
    [, $shop] = bookingClinic();
    $first = clinicService($shop, 60, ['name' => 'Relaxing massage']);
    $second = clinicService($shop, 90, ['name' => 'Deep tissue']);
    $doctor = clinicDoctor($shop, [$first, $second], ['name' => 'Giorgi']);
    $chat = chatOf($shop, 'relaxing and deep tissue on Tuesday');

    $offer = perform($shop, $chat, chatAction('find_times', ['service' => 'Relaxing massage', 'also_services' => ['Deep tissue'], 'date' => '2026-12-15']));

    // 150 minutes in all: the last start is 15:30 (ends 18:00), never later.
    expect($offer['times'])->not->toBeEmpty()
        ->and(collect($offer['times'])->every(fn (string $time): bool => $time <= '15:30'))->toBeTrue()
        ->and($offer['feedback'])->toContain('one after another')->toContain('150 minutes');

    $chat->update(['messages' => [['author' => 'Ana', 'fromShop' => false, 'text' => 'Tuesday 16:00 Ana 555 12 34 56', 'time' => null]]]);
    $late = perform($shop, $chat->refresh(), chatAction('book', ['service' => 'Relaxing massage', 'also_services' => ['Deep tissue'], 'date' => '2026-12-15', 'time' => '16:00', 'name' => 'Ana', 'phone' => '555 12 34 56']));

    expect($late['feedback'])->toContain('Nothing was booked')
        ->and(inShop($shop, fn () => Appointment::query()->count()))->toBe(0);

    $chat->update(['messages' => [['author' => 'Ana', 'fromShop' => false, 'text' => 'Tuesday 11:00 Ana 555 12 34 56', 'time' => null]]]);
    $done = perform($shop, $chat->refresh(), chatAction('book', ['service' => 'Relaxing massage', 'also_services' => ['Deep tissue'], 'date' => '2026-12-15', 'time' => '11:00', 'name' => 'Ana', 'phone' => '555 12 34 56']));
    $visits = inShop($shop, fn () => Appointment::query()->orderBy('starts_at')->get());

    expect($visits)->toHaveCount(2)
        ->and($visits[0]->ends_at->equalTo($visits[1]->starts_at))->toBeTrue()
        ->and($visits->pluck('doctor_id')->unique()->all())->toBe([$doctor->id])
        ->and($done['reply'])->toContain('Relaxing massage')->toContain('Deep tissue');
});

it('books two people for the same service one after another with one specialist, never at once', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 60, ['name' => 'Massage']);
    clinicDoctor($shop, [$service], ['name' => 'Giorgi']);
    $chat = chatOf($shop, 'two massages Tuesday 11:00, Ana 555 12 34 56');

    perform($shop, $chat, chatAction('book', ['service' => 'Massage', 'also_services' => ['Massage'], 'date' => '2026-12-15', 'time' => '11:00', 'name' => 'Ana', 'phone' => '555 12 34 56']));
    $visits = inShop($shop, fn () => Appointment::query()->orderBy('starts_at')->get());

    expect($visits)->toHaveCount(2)
        ->and($visits[1]->starts_at->gte($visits[0]->ends_at))->toBeTrue();
});

it('says so when no one specialist does all the services', function () {
    [, $shop] = bookingClinic();
    $first = clinicService($shop, 30, ['name' => 'Manicure']);
    $second = clinicService($shop, 30, ['name' => 'Lash removal']);
    clinicDoctor($shop, [$first], ['name' => 'A']);
    clinicDoctor($shop, [$second], ['name' => 'B']);
    $chat = chatOf($shop, 'manicure and lash removal Tuesday 11:00');

    $outcome = perform($shop, $chat, chatAction('find_times', ['service' => 'Manicure', 'also_services' => ['Lash removal'], 'date' => '2026-12-15']));

    expect($outcome['feedback'])->toContain('no single specialist does all')->toContain('Never say they are booked');
});

it('answers a change inside the notice window with one message and no second handover line', function () {
    [, $shop] = bookingClinic(['cancel_notice_hours' => 48]);
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    $doctor = clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'cancel please');
    clinicVisit($doctor, '2026-12-15 11:00', 30, ['chat_conversation_id' => $chat->id, 'service_id' => $service->id, 'service_name' => 'Haircut']);

    $outcome = perform($shop, $chat, chatAction('cancel', ['visit' => 1]));

    expect($outcome['handoff'])->toBe(HandoffReason::Requested)
        ->and($outcome['told'])->toBeTrue()
        ->and($outcome['reply'])->toContain('48 hours')->toContain('told our team')->not->toContain('too close');
});

it('offers only times of the part of the day asked for, and says so when there are none', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    $doctor = clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'tomorrow after 5pm');

    $evening = perform($shop, $chat, chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-15', 'not_before' => '17:00']));

    expect($evening['times'])->not->toBeEmpty()
        ->and(collect($evening['times'])->every(fn (string $time): bool => $time >= '17:00'))->toBeTrue();

    clinicVisit($doctor, '2026-12-15 17:00', 60);
    $none = perform($shop, $chat, chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-15', 'not_before' => '17:00']));

    expect($none['feedback'])->toContain('Nothing is free after 17:00');
});

it('does not offer overlapping or crowded times', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'Tuesday around 10:20');

    $offer = perform($shop, $chat, chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '10:20']));
    // The selection to offer; the full list after it is only for "any other times?".
    preg_match_all('/\d{2}:\d{2}(?=, Nika)/', (string) $offer['feedback'], $selection);
    $minutes = collect($selection[0])->map(fn (string $time): int => (int) substr($time, 0, 2) * 60 + (int) substr($time, 3))->sort()->values();

    expect($minutes->count())->toBeGreaterThan(1)
        ->and($minutes->every(fn (int $minute, int $index): bool => $index === 0 || $minute - $minutes[$index - 1] >= 60))->toBeTrue();
});

it('tells the assistant a free service is free, never 0', function () {
    [, $shop] = bookingClinic();
    clinicDoctor($shop, [clinicService($shop, 20, ['name' => 'Consultation', 'price' => 0])], ['name' => 'Nika']);

    $prompt = inShop($shop, fn (): string => app(ClinicPrompt::class)->instructions($shop, true));

    expect($prompt)->toContain('Consultation: free (no charge)')->and($prompt)->toContain('Consultation (free (no charge)');
});

it('grounds an appointments assistant: no invented policies, no handoff for rude chat, one language', function () {
    $shop = Shop::factory()->create(['business_type' => 'appointments', 'settings' => ['appointment_kind' => AppointmentKind::Spa->value]]);

    $prompt = inShop($shop, fn (): string => app(AppointmentsPrompt::class)->instructions($shop, true));

    expect($prompt)->toContain('Grounding (strict)', 'deposits, minimum ages', 'rude, joking or off-topic message', 'never an English word in the middle of a Georgian sentence', '"also_services"', 'Never answer such a message with "shall I book it?"');
});

it('keeps the new fields in the action schema', function () {
    $action = app(ClinicPrompt::class)->schema(true)['properties']['action'];

    expect($action['required'])->toContain('also_services', 'not_before', 'not_after');
});

it('tells the assistant a fixed price is exact and only a starting price is "from"', function () {
    [, $shop] = bookingClinic();
    $shop->update(['business_type' => 'appointments', 'settings' => [...$shop->settings, 'appointment_kind' => AppointmentKind::Auto->value]]);
    $fixed = clinicService($shop, 120, ['name' => 'Full detailing', 'price' => 30000, 'price_from' => false]);
    $from = clinicService($shop, 60, ['name' => 'Polish', 'price' => 8000, 'price_from' => true]);
    clinicDoctor($shop, [$fixed, $from], ['name' => 'Nika']);

    $prompt = inShop($shop, fn (): string => app(AppointmentsPrompt::class)->instructions($shop, true));

    expect($prompt)->toContain('Full detailing: ')->toContain('(fixed price)')->toContain('(a starting price)')
        ->toContain('is exactly what the service costs', 'never "the final price depends on the visit/car/size"')
        ->and(preg_match('/Full detailing: [^\n]*from/', $prompt))->toBe(0)
        ->and($prompt)->toMatch('/Polish: from [^\n]*\(a starting price\)/')
        ->and($prompt)->not->toContain('the final one depends on the visit');
});

it('tells the assistant to state an operational policy only when written, and otherwise to hand off', function () {
    $shop = Shop::factory()->create(['business_type' => 'appointments', 'settings' => ['appointment_kind' => AppointmentKind::Auto->value]]);

    $prompt = inShop($shop, fn (): string => app(AppointmentsPrompt::class)->instructions($shop, true));

    expect($prompt)->toContain('Operational policies', 'waiting at the business or dropping off', 'never "you can wait here or drop it off"', 'hand off with "unsure"', 'never answer one time by guessing and another time by handing off');
});

it('gives the assistant the Georgian and Latin-letter part-of-day rules, in the prompt and in the schema', function () {
    $shop = Shop::factory()->create(['business_type' => 'appointments', 'settings' => ['appointment_kind' => AppointmentKind::Barbershop->value]]);
    $prompt = inShop($shop, fn (): string => app(AppointmentsPrompt::class)->instructions($shop, true));
    $schema = json_encode(app(AppointmentsPrompt::class)->schema($shop, true), JSON_UNESCAPED_UNICODE);

    expect($prompt)->toContain('საღამოს', 'saghamos', 'დილით', 'dilit', 'ლანჩის შემდეგ', '6-ის შემდეგ', 'never both empty', 'Saturday morning is full')
        ->and($schema)->toContain('საღამოს', 'saghamos', '6-ის შემდეგ', 'dilit');
    expect(inShop($shop, fn (): string => app(AppointmentsPrompt::class)->instructions($shop, false)))->not->toContain('Part of the day');
});

it('never tells the assistant to read a photo, and never to say a/an wrongly', function () {
    $shop = Shop::factory()->create(['business_type' => 'appointments', 'settings' => ['appointment_kind' => AppointmentKind::Nails->value]]);

    $prompt = inShop($shop, fn (): string => app(AppointmentsPrompt::class)->instructions($shop, true));

    expect($prompt)->toContain('[a photo or a voice message]', 'never "a appointment"')
        ->and($prompt)->not->toContain('[a photo and no words]', 'I can see your photo', 'the specialist can look at it at the appointment');
});

it('tells the assistant to write only the owner\'s names in their own script inside Georgian replies', function () {
    $shop = Shop::factory()->create(['business_type' => 'appointments', 'settings' => ['appointment_kind' => AppointmentKind::Spa->value]]);

    expect(inShop($shop, fn (): string => app(AppointmentsPrompt::class)->instructions($shop, true)))->toContain('in their original script', 'never "50 ₾" mixed in a Georgian sentence');
});

it('reads the part of the day from Georgian, Latin-letter Georgian and English words', function (string $text, ?string $from, ?string $to) {
    expect(ClinicBooking::windowIn($text))->toBe(['from' => $from, 'to' => $to]);
})->with([
    'evening ka' => ['ხვალ საღამოს მომიცლია', '17:00', null],
    'evening latin' => ['xval saghamos shemidzlia?', '17:00', null],
    'evening en' => ['tomorrow evening', '17:00', null],
    'after 6 ka' => ['ხვალ საღამოს 6-ის შემდეგ', '18:00', null],
    'after 6 latin' => ['xval saghamos 6is shemdeg', '18:00', null],
    'after 6 en' => ['can I come tomorrow after 6?', '18:00', null],
    'after 6 pm' => ['after 6 pm', '18:00', null],
    'after 10 am' => ['after 10', '10:00', null],
    'morning ka' => ['შაბათს დილით', null, '11:59'],
    'morning latin' => ['shabats dilit', null, '11:59'],
    'morning en' => ['Saturday morning please', null, '11:59'],
    'after lunch ka' => ['ლანჩის შემდეგ მოვალ', '12:00', '17:00'],
    'noon ka' => ['შუადღით', '12:00', '17:00'],
    'before 2 ka' => ['2-მდე', null, '14:00'],
    'before 2 en' => ['before 2', null, '14:00'],
    'nothing' => ['ხვალ ჩამწერეთ თმის შეჭრაზე', null, null],
]);

it('applies the part of the day from the client\'s own words when the model left it empty', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    $doctor = clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'ხვალ საღამოს 6-ის შემდეგ');

    $none = perform($shop, $chat, chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-15']));

    // The shop closes at 18:00: nothing starts after 18:00, so the reply must say so and still give the nearest times.
    expect($none['feedback'])->toContain('Nothing is free after 18:00')->toContain('Say so plainly first')
        ->and($none['times'])->not->toBeEmpty()
        ->and($none['reply'])->toContain('Nothing is free at that time of day');

    $chat->update(['messages' => [['author' => 'Ana', 'fromShop' => false, 'text' => 'xval saghamos', 'time' => null]]]);
    $evening = perform($shop, $chat->refresh(), chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-15']));

    expect($evening['times'])->not->toBeEmpty()
        ->and(collect($evening['times'])->every(fn (string $time): bool => $time >= '17:00'))->toBeTrue();

    // A window the model did give is never overridden, and an exact time is not a part of the day.
    $given = perform($shop, $chat->refresh(), chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-15', 'not_before' => '10:00', 'not_after' => '11:00']));
    $exact = perform($shop, $chat->refresh(), chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '12:00']));

    expect(collect($given['times'])->every(fn (string $time): bool => $time <= '11:00'))->toBeTrue()
        ->and($exact['times'])->toContain('12:00');
    expect($doctor->id)->toBeInt();
});

it('says the morning is full before offering other days', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 60, ['name' => 'Haircut']);
    $doctor = clinicDoctor($shop, [$service], ['name' => 'Nika']);

    foreach (['10:00', '11:00'] as $at) {
        clinicVisit($doctor, "2026-12-19 {$at}", 60);
    }

    $chat = chatOf($shop, 'shabats dilit');
    $offer = perform($shop, $chat, chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-19']));

    expect($offer['feedback'])->toContain('Nothing is free before 11:59 on 2026-12-19')->toContain('Say so plainly first');
});

it('asks "Shall I move it to ...?" when only one time is free, and tells why the times changed', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    $doctor = clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'move it to Tuesday 12:00');
    $visit = clinicVisit($doctor, '2026-12-16 15:00', 30, ['chat_conversation_id' => $chat->id, 'service_id' => $service->id, 'service_name' => 'Haircut']);

    // Everything on Tuesday is taken except 13:00.
    foreach (['10:00', '10:30', '11:00', '11:30', '12:00', '12:30', '13:30', '14:00', '14:30', '15:00', '15:30', '16:00', '16:30', '17:00', '17:30'] as $at) {
        clinicVisit($doctor, "2026-12-15 {$at}", 30);
    }

    $outcome = perform($shop, $chat, chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-15', 'visit' => 1]));

    expect($outcome['options'])->toHaveCount(1)
        ->and($outcome['feedback'])->toContain('Shall I move it to 13:00?')->toContain('never "which one suits you"')->toContain('say in a few words why these are different')->toContain('that one was just taken')
        ->and($outcome['reply'])->toContain('Shall I move your visit there?')->not->toContain('Which one suits you');
    expect($visit->id)->toBeInt();
});

it('words every line of a booking confirmation in Georgian, with no English frame text', function () {
    [, $shop] = bookingClinic();
    $shop->update(['business_type' => 'appointments', 'address' => 'Chavchavadze Ave 37', 'settings' => [...$shop->settings, 'appointment_kind' => AppointmentKind::Barbershop->value]]);
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'xval Haircut 14:00 chamicerit, Sandro 555 99 88 77');

    $outcome = inShop($shop, fn (): array => app(ClinicBooking::class)->perform(chatAction('book', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '14:00', 'name' => 'Sandro', 'phone' => '555 99 88 77']), $chat, $shop, 'ka'));

    expect($outcome['reply'])->toContain('ჩაგწერეთ')->toContain('მისამართი: Chavchavadze Ave 37.')
        ->and(preg_replace('/https?:\/\/\S+|Haircut|Nika|Sandro|Chavchavadze Ave 37/u', '', $outcome['reply']))->not->toMatch('/[A-Za-z]{3,}/');

    $free = inShop($shop, fn (): array => app(ClinicBooking::class)->perform(chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-16']), $chat, $shop, 'ka'));

    expect(preg_replace('/Haircut|Nika/u', '', $free['reply']))->not->toMatch('/[A-Za-z]{3,}/');
});

function appointmentsShop(): array
{
    [$owner, $shop] = bookingClinic();
    $shop->update(['business_type' => 'appointments', 'settings' => [...$shop->settings, 'appointment_kind' => AppointmentKind::Auto->value]]);

    return [$owner, $shop->refresh()];
}

it('tells the assistant today and tomorrow with their weekdays', function () {
    [, $shop] = bookingClinic();
    $chat = chatOf($shop, 'hi');

    $note = inShop($shop, fn (): string => app(ClinicBooking::class)->note($chat, $shop, 'en'));

    expect($note)->toContain('Today is Monday, 14 December (2026-12-14); tomorrow is Tuesday, 15 December (2026-12-15)')
        ->toContain('is Wednesday, 16 December (2026-12-16), never tomorrow')
        ->toContain('bookings are open until');
});

it('turns a date the model gave as today into tomorrow when the client said tomorrow', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'can I come tomorrow for a haircut?');

    $outcome = perform($shop, $chat, chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-14']));

    expect($outcome['feedback'])->toContain('2026-12-15')->not->toContain('- 2026-12-14');
});

it('reads a past day and month as the next time it comes round', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'haircut on 15 March');

    $outcome = perform($shop, $chat, chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-03-15']));

    expect($outcome['feedback'])->toContain('2027-03-15')->toContain('further ahead');
});

it('drops a self-correction from a reply', function () {
    expect(ClinicBooking::withoutSelfCorrection('Tomorrow, Tuesday. Wait, tomorrow is Wednesday. We have 11:00 free.'))->toBe('Tomorrow, Tuesday. We have 11:00 free.')
        ->and(ClinicBooking::withoutSelfCorrection('We have 11:00 free.'))->toBe('We have 11:00 free.');
});

it('books the first offered time when the client says "yes" or "the earliest" and has given name and number', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'haircut Tuesday please');
    $offer = perform($shop, $chat, chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-15']));
    $chat->update(['messages' => [['author' => 'Ana', 'fromShop' => true, 'text' => 'Free: '.implode(', ', $offer['times']), 'time' => null], ['author' => 'Ana', 'fromShop' => false, 'text' => 'the earliest one, Sandro Lee 555 99 88 77', 'time' => null]]]);

    $outcome = perform($shop, $chat->refresh(), chatAction('find_times', ['service' => 'Haircut', 'name' => 'Sandro Lee', 'phone' => '555 99 88 77']));

    expect($outcome['reply'])->toContain('You are booked')->toContain($offer['options'][0]['time'])
        ->and(inShop($shop, fn () => Appointment::query()->count()))->toBe(1);
});

it('books at once from a word that is not the English service name and states what was booked', function () {
    [, $shop] = appointmentsShop();
    $service = clinicService($shop, 30, ['name' => 'Oil change', 'price' => 5000]);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'zetis gamocvla xval 14:00, Sandro Lee 555 99 88 77');

    $outcome = perform($shop, $chat, chatAction('book', ['service' => 'Oil change', 'date' => '2026-12-15', 'time' => '14:00', 'name' => 'Sandro Lee', 'phone' => '555 99 88 77']));

    expect($outcome['reply'])->toContain('You are booked: Oil change')->toContain('Price: ')->toContain('about 30 minutes')->toContain('under the name Sandro Lee')
        ->and(inShop($shop, fn () => Appointment::query()->count()))->toBe(1);
});

it('books each of two people under their own name and keeps one script in a name', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'haircut for Anna and her husband Zurab Beridze at 14:00');

    perform($shop, $chat, chatAction('book', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '14:00', 'name' => 'Anna Beridze', 'visit_for_name' => 'Zurab Beridze', 'phone' => '555 99 88 77']));

    expect(inShop($shop, fn () => Appointment::query()->value('patient_name')))->toBe('Zurab Beridze')
        ->and(PatientName::clean('nana ბერიძე'))->toBe('ნანა ბერიძე')
        ->and(PatientName::clean('დato კვარაცხელია'))->toBe('დატო კვარაცხელია')
        ->and(PatientName::clean('saxeli dato kvaratskhelia'))->toBe('dato kvaratskhelia');
});

it('says clearly that the visit limit is reached, with no handoff', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'haircut 10:00 11:00 12:00, Ana Beridze 555 99 88 77');

    foreach (['10:00', '11:00'] as $at) {
        perform($shop, $chat, chatAction('book', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => $at, 'name' => 'Ana Beridze', 'phone' => '555 99 88 77']));
    }

    $third = perform($shop, $chat, chatAction('book', ['service' => 'Haircut', 'date' => '2026-12-16', 'time' => '12:00', 'name' => 'Ana Beridze', 'phone' => '555 99 88 77']));

    expect($third['handoff'])->toBeNull()->and($third['reply'])->toContain('one person can book (2)');
});

it('refuses a second visit for the same client at an overlapping time', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 60, ['name' => 'Haircut']);
    $beard = clinicService($shop, 30, ['name' => 'Beard']);
    clinicDoctor($shop, [$service, $beard], ['name' => 'Nika']);
    clinicDoctor($shop, [$service, $beard], ['name' => 'Lasha']);
    $chat = chatOf($shop, 'haircut beard 10:00 10:30 Ana Beridze 555 99 88 77');
    perform($shop, $chat, chatAction('book', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '10:00', 'name' => 'Ana Beridze', 'phone' => '555 99 88 77']));

    $again = perform($shop, $chat, chatAction('book', ['service' => 'Beard', 'date' => '2026-12-15', 'time' => '10:30', 'name' => 'Ana Beridze', 'phone' => '555 99 88 78']));

    expect($again['handoff'])->toBeNull()->and($again['reply'])->toContain('already have a visit at that time')
        ->and(inShop($shop, fn () => Appointment::query()->count()))->toBe(1);
});

it('rejects a phone number of the wrong length at once and keeps the car details on the visit', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'haircut 14:00 Ana Beridze 12345');

    $bad = perform($shop, $chat, chatAction('book', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '14:00', 'name' => 'Ana Beridze', 'phone' => '12345']));
    $good = perform($shop, $chat, chatAction('book', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '14:00', 'name' => 'Ana Beridze', 'phone' => '555 99 88 77', 'details' => 'Toyota Prius, AB-123-CD']));

    expect($bad['reply'])->toContain('does not look like a mobile number')
        ->and($good['reply'])->toContain('You are booked')
        ->and(inShop($shop, fn () => Appointment::query()->value('note')))->toBe('Toyota Prius, AB-123-CD');
});

it('ends a booking confirmation with how to cancel here, or by the link', function () {
    [, $shop] = appointmentsShop();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'haircut xval 14:00 Sandro Lee 555 99 88 77');

    $outcome = perform($shop, $chat, chatAction('book', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '14:00', 'name' => 'Sandro Lee', 'phone' => '555 99 88 77']));
    $visit = inShop($shop, fn () => Appointment::query()->sole());

    expect($outcome['reply'])->toContain('To cancel, just write "cancel my booking" here, or use this link: '.ManageLink::urlFor($visit));

    $ka = inShop($shop, fn (): array => app(ClinicBooking::class)->perform(chatAction('book', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '14:00', 'name' => 'Sandro Lee', 'phone' => '555 99 88 77']), $chat, $shop, 'ka'));

    expect($ka['reply'])->toContain('გააუქმეთ ჩემი ჯავშანი');
});

it('cancels the only visit on a plain cancel and does not lose it on a later "yes"', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'haircut 14:00 Ana Beridze 555 99 88 77');
    perform($shop, $chat, chatAction('book', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '14:00', 'name' => 'Ana Beridze', 'phone' => '555 99 88 77']));

    $cancelled = perform($shop, $chat, chatAction('cancel'));
    $again = perform($shop, $chat, chatAction('cancel'));

    expect($cancelled['reply'])->toContain('cancelled')
        ->and($again['reply'])->toContain('already cancelled')->and($again['feedback'])->toBeNull();
});

it('books the day and hour the client said, not the ones the model misread', function (string $text, string $date, string $time, string $expected) {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, $text);

    perform($shop, $chat, chatAction('find_times', ['service' => 'Haircut', 'date' => $date, 'time' => $time, 'name' => 'ოთო', 'phone' => '599020306']));

    expect(inShop($shop, fn () => ClinicTime::local($shop, Appointment::query()->sole()->starts_at)->format('Y-m-d H:i')))->toBe($expected);
})->with([
    'the day after tomorrow read as tomorrow' => ['ზეგ 15:00-ზე თმის შეჭრა მინდა, ოთო 599020306', '2026-12-15', '15:00', '2026-12-16 15:00'],
    'in Latin letters' => ['zeg 11ze tmis shechra minda, oto 599020306', '2026-12-15', '11:00', '2026-12-16 11:00'],
    'half of the fifth hour read an hour late' => ['ხვალ ხუთის ნახევარზე თმის შეჭრა მინდა, ოთო 599020306', '2026-12-15', '17:30', '2026-12-15 16:30'],
    'half of the twelfth hour' => ['ხვალ თორმეტის ნახევარზე თმის შეჭრა, ოთო 599020306', '2026-12-15', '12:30', '2026-12-15 11:30'],
    'half in Latin letters, both misread' => ['zeg 5is naxevarze tmis shechra, oto 599020306', '2026-12-15', '17:30', '2026-12-16 16:30'],
]);

it('gives the assistant every free time of the day, so it never says there are no others', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'any other times on Tuesday?');

    $offer = perform($shop, $chat, chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-15']));
    $selection = collect($offer['times'])->unique();

    expect($offer['feedback'])->toContain('Every free start')
        ->toContain('Never say there are no other times')
        ->and($selection->count())->toBeGreaterThan(4)
        ->and(collect($offer['options'])->pluck('time')->unique()->sort()->values()->all())->toBe($selection->sort()->values()->all());
});

it('says the total of several services and asks again for a number that is no mobile number', function () {
    [, $shop] = bookingClinic();
    $wash = clinicService($shop, 45, ['name' => 'Exterior wash', 'price' => 2500]);
    $inside = clinicService($shop, 90, ['name' => 'Interior cleaning', 'price' => 7000]);
    clinicDoctor($shop, [$wash, $inside], ['name' => 'Nika']);
    $chat = chatOf($shop, 'Inside and outside on Tuesday, Tom Hill, phone 12345');

    $offer = perform($shop, $chat, chatAction('find_times', ['service' => 'Exterior wash', 'also_services' => ['Interior cleaning'], 'date' => '2026-12-15', 'name' => 'Tom Hill', 'phone' => '12345']));

    expect($offer['feedback'])->toContain('Together they cost 95')
        ->toContain('not a complete mobile number')
        ->and($offer['reply'])->toContain('does not look like a mobile number');
});

/** A chat with these messages, "fromShop" first. */
function chatWith(Shop $shop, array $texts): ChatConversation
{
    return inShop($shop, fn (): ChatConversation => ChatConversation::factory()->create([
        'shop_id' => $shop->id,
        'messages' => array_map(fn (array $text): array => ['author' => 'Ana', 'fromShop' => $text[0], 'text' => $text[1], 'time' => null], $texts),
    ]));
}

it('takes a first name written beside the number, or as the answer to the question for it', function (array $texts, ?string $name) {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'თმის შეჭრა']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);

    $outcome = perform($shop, chatWith($shop, $texts), chatAction('book', ['service' => 'თმის შეჭრა', 'date' => '2026-12-15', 'time' => '15:00']));
    $visit = inShop($shop, fn () => Appointment::query()->first());

    expect($visit?->patient_name)->toBe($name)
        ->and($name !== null || str_contains($outcome['reply'], 'your name.'))->toBeTrue();
})->with([
    'beside the number, in Latin letters' => [[[false, 'xval 15:00ze tmis shechra, oto 599030301']], 'Oto'],
    'a comma before the number' => [[[false, 'ხვალ 15:00-ზე თმის შეჭრა, ზურა, 599030301']], 'ზურა'],
    'name and number in two messages' => [[[false, 'ხვალ 15:00-ზე თმის შეჭრა მინდა'], [true, '15:00 თავისუფალია. მომწერეთ სახელი და ნომერი.'], [false, 'ნინი'], [true, 'მომწერეთ ნომერი.'], [false, '599030301']], 'ნინი'],
    'a request is no name' => [[[false, 'ხვალ 15:00-ზე თმის შეჭრა, დამირეკეთ 599030301']], null],
    'a service is no name' => [[[false, 'ხვალ 15:00, თმის შეჭრა, 599030301']], null],
]);

it('corrects the name or number on the visit booked in this chat', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'Haircut Tuesday 15:00, George 599040010');
    perform($shop, $chat, chatAction('book', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '15:00', 'name' => 'George', 'phone' => '599040010']));

    $name = perform($shop, $chat, chatAction('correct', ['visit' => 1, 'name' => 'Irakli']));
    $phone = perform($shop, $chat, chatAction('correct', ['phone' => '599040012']));
    $bad = perform($shop, $chat, chatAction('correct', ['phone' => '123']));
    $visit = inShop($shop, fn () => Appointment::query()->sole());

    expect($name['reply'])->toContain('under the name Irakli')
        ->and($phone['reply'])->toContain('Corrected')
        ->and($bad['reply'])->toContain('does not look like a mobile number')
        ->and($visit->patient_name)->toBe('Irakli')
        ->and($visit->patient_phone)->toBe('+995599040012');
});

it('books two services at the two times they were asked for', function () {
    [, $shop] = bookingClinic();
    $skin = clinicService($shop, 30, ['name' => 'Skin check']);
    $heart = clinicService($shop, 20, ['name' => 'ECG']);
    clinicDoctor($shop, [$skin, $heart], ['name' => 'Nino']);
    $chat = chatOf($shop, 'Skin check Tuesday 11:00 and ECG at 12:00, Natia Dvali 599040017');

    $outcome = perform($shop, $chat, chatAction('book', ['service' => 'Skin check', 'date' => '2026-12-15', 'time' => '11:00', 'name' => 'Natia Dvali', 'phone' => '599040017',
        'also_visits' => [['service' => 'ECG', 'doctor' => '', 'date' => '', 'time' => '12:00']]]));
    $times = inShop($shop, fn () => Appointment::query()->orderBy('starts_at')->get()->map(fn (Appointment $visit): string => $visit->service_name.' '.ClinicTime::local($shop, $visit->starts_at)->format('H:i'))->all());

    expect($times)->toBe(['Skin check 11:00', 'ECG 12:00'])
        ->and($outcome['reply'])->toContain('11:00')->toContain('12:00');
});

it('says the second visit is not booked when its time is not free', function () {
    [, $shop] = bookingClinic();
    $skin = clinicService($shop, 60, ['name' => 'Skin check']);
    $heart = clinicService($shop, 20, ['name' => 'ECG']);
    clinicDoctor($shop, [$skin, $heart], ['name' => 'Nino']);
    $chat = chatOf($shop, 'Skin check Tuesday 11:00 and ECG at 11:30, Natia Dvali 599040017');

    $outcome = perform($shop, $chat, chatAction('book', ['service' => 'Skin check', 'date' => '2026-12-15', 'time' => '11:00', 'name' => 'Natia Dvali', 'phone' => '599040017',
        'also_visits' => [['service' => 'ECG', 'doctor' => '', 'date' => '', 'time' => '11:30']]]));

    expect(inShop($shop, fn () => Appointment::query()->count()))->toBe(1)
        ->and($outcome['reply'])->toContain('ECG at 11:30 is not booked yet');
});

it('answers a bare yes after a confirmation itself, and nothing else', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'Haircut Tuesday 15:00, George 599040010');
    $booked = perform($shop, $chat, chatAction('book', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '15:00', 'name' => 'George', 'phone' => '599040010']));
    $after = function (string $shopSaid, string $client) use ($shop, $chat): ?string {
        $chat->update(['messages' => [...$chat->messages, ['author' => 'Shop', 'fromShop' => true, 'text' => $shopSaid, 'time' => null], ['author' => 'Ana', 'fromShop' => false, 'text' => $client, 'time' => null]]]);

        return inShop($shop, fn (): ?string => app(ClinicBooking::class)->acknowledged($chat->refresh(), $shop, 'en'));
    };

    expect($after($booked['reply'], 'კი'))->toContain('See you on')->toContain('15:00')
        ->and($after($booked['reply'], 'yes, and where are you?'))->toBeNull()
        ->and($after('15:00 is free. Shall I book it?', 'yes'))->toBeNull();
});

it('says a visit is too long for the rest of the day, not that the time is taken', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 240, ['name' => 'Large tattoo']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $offer = fn (string $time): array => perform($shop, chatOf($shop, "large tattoo Tuesday {$time}"), chatAction('find_times', ['service' => 'Large tattoo', 'date' => '2026-12-15', 'time' => $time]));

    expect($offer('16:00')['feedback'])->toContain('too long to finish before closing')
        ->and($offer('23:00')['feedback'])->toContain('outside the working hours');
});

it('takes the name and number as agreement to the one time that was offered', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 60, ['name' => 'Lash extensions']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatWith($shop, [[false, 'წამწამების დაგრძელება მინდა ხვალ 12:00-ზე']]);
    perform($shop, $chat, chatAction('find_times', ['service' => 'Lash extensions', 'date' => '2026-12-15', 'time' => '12:00']));
    $chat->update(['messages' => [...$chat->messages, ['author' => 'Shop', 'fromShop' => true, 'text' => '12:00 თავისუფალია. მომწერეთ სახელი და ნომერი.', 'time' => null], ['author' => 'Ana', 'fromShop' => false, 'text' => 'ელენე, 599200202', 'time' => null]]]);

    // The model lost the time and wrote the service in its own words.
    perform($shop, $chat->refresh(), chatAction('find_times', ['service' => 'წამწამების დაგრძელება', 'date' => '2026-12-15']));

    expect(inShop($shop, fn (): string => ClinicTime::local($shop, Appointment::query()->sole()->starts_at)->format('Y-m-d H:i')))->toBe('2026-12-15 12:00');
});

it('moves the visit when they say yes to the day and time the business asked about', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'Haircut Tuesday 15:00, George 599040010');
    perform($shop, $chat, chatAction('book', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '15:00', 'name' => 'George', 'phone' => '599040010']));
    $chat->update(['messages' => [['author' => 'Shop', 'fromShop' => true, 'text' => 'გადავიტანოთ ხუთშაბათს 17 დეკემბერს 12:00-ზე?', 'time' => null], ['author' => 'Ana', 'fromShop' => false, 'text' => 'კი გადმომიტანეთ', 'time' => null]]]);

    perform($shop, $chat->refresh(), chatAction('find_times', ['service' => 'Haircut', 'visit' => 1]));

    expect(inShop($shop, fn (): string => ClinicTime::local($shop, Appointment::query()->sole()->starts_at)->format('Y-m-d H:i')))->toBe('2026-12-17 12:00');
});

it('asks which service when the words fit two of them, and only then', function (string $text, bool $asks) {
    [, $shop] = bookingClinic();
    $relax = clinicService($shop, 60, ['name' => 'მოდუნების მასაჟი']);
    $deep = clinicService($shop, 90, ['name' => 'ღრმა მასაჟი']);
    clinicDoctor($shop, [$relax, $deep], ['name' => 'Nika']);

    $outcome = perform($shop, chatOf($shop, $text), chatAction('book', ['service' => 'მოდუნების მასაჟი', 'date' => '2026-12-15', 'time' => '15:00', 'name' => 'ლელა', 'phone' => '599050002']));

    expect(str_contains((string) $outcome['feedback'], 'fits several services'))->toBe($asks)
        ->and(inShop($shop, fn (): int => Appointment::query()->count()))->toBe($asks ? 0 : 1);
})->with([
    'only "massage"' => ['ხვალ 15:00-ზე მასაჟი მინდა, ლელა 599050002', true],
    'the relaxing one' => ['ხვალ 15:00-ზე მოდუნების მასაჟი მინდა, ლელა 599050002', false],
]);

it('books the service whose whole name they said although another one holds the same word', function () {
    [, $shop] = bookingClinic();
    $plain = clinicService($shop, 60, ['name' => 'მანიკური']);
    $gel = clinicService($shop, 90, ['name' => 'მანიკური გელ-ლაქით']);
    clinicDoctor($shop, [$plain, $gel], ['name' => 'Nika']);

    perform($shop, chatOf($shop, 'ხვალ 15:00-ზე მანიკური მინდა, ლელა 599050002'), chatAction('book', ['service' => 'მანიკური', 'date' => '2026-12-15', 'time' => '15:00', 'name' => 'ლელა', 'phone' => '599050002']));

    expect(inShop($shop, fn (): string => Appointment::query()->sole()->service_name))->toBe('მანიკური');
});

it('tells when the visit would finish, and gives the reason a time cannot be booked', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 60, ['name' => 'Massage']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $offer = fn (string $time): array => perform($shop, chatOf($shop, "massage Tuesday {$time}"), chatAction('find_times', ['service' => 'Massage', 'date' => '2026-12-15', 'time' => $time]));
    $free = $offer('15:00');
    $odd = $offer('15:10');

    expect($free['feedback'])->toContain('would finish at 16:00')
        ->and($free['times'])->toContain('16:00')
        ->and($odd['feedback'])->toContain('visits start only at set times')
        ->and($odd['reply'])->toContain('I cannot book 15:10.');
});

it('moves the visit after a yes, whichever way the model fills the action', function (array $action) {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 60, ['name' => 'მანიკური']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatWith($shop, [[false, 'სამშაბათს 12:00-ზე მანიკური, ელენე 599050006']]);
    $say = function (bool $fromShop, string $text) use ($chat): void {
        $chat->update(['messages' => [...$chat->messages, ['author' => $fromShop ? 'Shop' : 'Ana', 'fromShop' => $fromShop, 'text' => $text, 'time' => null]]]);
    };
    $say(true, perform($shop, $chat, chatAction('book', ['service' => 'მანიკური', 'date' => '2026-12-15', 'time' => '12:00', 'name' => 'ელენე', 'phone' => '599050006']))['reply']);
    $say(false, 'უკაცრავად, შეიძლება 16:00-ზე გადავიტანოთ?');
    perform($shop, $chat, chatAction('find_times', ['service' => 'მანიკური', 'date' => '2026-12-15', 'time' => '16:00', 'visit' => 1]));
    $say(true, 'დიახ, სამშაბათს 15 დეკემბერს 16:00-ზე თავისუფალია. გადავიტანოთ?');
    $say(false, 'კი');

    perform($shop, $chat, chatAction($action['type'], $action));

    expect(inShop($shop, fn (): array => Appointment::query()->get()->map(fn (Appointment $visit): string => ClinicTime::local($shop, $visit->starts_at)->format('H:i'))->all()))->toBe(['16:00']);
})->with([
    'move' => [['type' => 'move', 'visit' => 1, 'service' => 'მანიკური', 'date' => '2026-12-15', 'time' => '16:00']],
    'move without the time' => [['type' => 'move', 'visit' => 1]],
    'move without the visit' => [['type' => 'move', 'service' => 'მანიკური', 'date' => '2026-12-15', 'time' => '16:00']],
    'find_times again' => [['type' => 'find_times', 'visit' => 1, 'service' => 'მანიკური', 'date' => '2026-12-15', 'time' => '16:00']],
    'find_times without the visit' => [['type' => 'find_times', 'service' => 'მანიკური', 'date' => '2026-12-15', 'time' => '16:00']],
    'book' => [['type' => 'book', 'service' => 'მანიკური', 'date' => '2026-12-15', 'time' => '16:00', 'name' => 'ელენე', 'phone' => '599050006']],
    'book with the visit' => [['type' => 'book', 'visit' => 1, 'service' => 'მანიკური', 'date' => '2026-12-15', 'time' => '16:00']],
]);

it('carries out a yes to the offered time even when the model filled no action', function (string $yes, bool $agrees) {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 60, ['name' => 'Manicure']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatWith($shop, [[false, 'Is Tuesday 16:00 free for a manicure?']]);
    perform($shop, $chat, chatAction('find_times', ['service' => 'Manicure', 'date' => '2026-12-15', 'time' => '16:00', 'name' => '', 'phone' => '']));
    $chat->update(['messages' => [['author' => 'Ana', 'fromShop' => false, 'text' => 'Ana 599050006', 'time' => null], ['author' => 'Shop', 'fromShop' => true, 'text' => '16:00 is free. Shall I book it?', 'time' => null], ['author' => 'Ana', 'fromShop' => false, 'text' => $yes, 'time' => null]]]);

    $action = inShop($shop, fn (): ?array => app(ClinicBooking::class)->agreedAction($chat->refresh(), $shop));

    expect($action['time'] ?? null)->toBe($agrees ? '16:00' : null);
})->with([
    'yes' => ['yes', true],
    'კი' => ['კი', true],
    'a question' => ['ok, how much is it?', false],
    'something else' => ['let me think', false],
]);

it('books another visit, and moves nothing, when they ask for one more', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'მაკიაჟი']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'სამშაბათს 11:00-ზე მაკიაჟი, თაკო 599040004');
    perform($shop, $chat, chatAction('book', ['service' => 'მაკიაჟი', 'date' => '2026-12-15', 'time' => '11:00', 'name' => 'თაკო', 'phone' => '599040004']));
    $chat->update(['messages' => [...$chat->messages, ['author' => 'Shop', 'fromShop' => true, 'text' => 'ჩაგწერეთ 11:00-ზე.', 'time' => null], ['author' => 'Ana', 'fromShop' => false, 'text' => 'ოთხშაბათს 12:00-ზეც მინდა მაკიაჟი', 'time' => null]]]);

    perform($shop, $chat->refresh(), chatAction('find_times', ['service' => 'მაკიაჟი', 'date' => '2026-12-16', 'time' => '12:00', 'name' => '', 'phone' => '']));

    expect(inShop($shop, fn (): int => Appointment::query()->count()))->toBe(2);
});

it('gives the total when several services are booked together', function () {
    [, $shop] = bookingClinic();
    $shop->update(['business_type' => 'appointments', 'settings' => [...$shop->settings, 'appointment_kind' => AppointmentKind::Auto->value]]);
    $wash = clinicService($shop, 45, ['name' => 'Exterior wash', 'price' => 2500]);
    $inside = clinicService($shop, 90, ['name' => 'Interior cleaning', 'price' => 7000]);
    clinicDoctor($shop, [$wash, $inside], ['name' => 'Nika']);

    $outcome = perform($shop, chatOf($shop, 'Exterior wash and interior cleaning Tuesday 10:00, Vano 599020318'), chatAction('book', ['service' => 'Exterior wash', 'also_services' => ['Interior cleaning'], 'date' => '2026-12-15', 'time' => '10:00', 'name' => 'Vano', 'phone' => '599020318']));

    expect($outcome['reply'])->toMatch('/Total for everything:[^.]*95/')
        ->and(substr_count($outcome['reply'], 'cancel my booking'))->toBe(1);
});

it('moves the visit when the request names only the hour, or the same hour was offered on several days', function (string $asked, string $told, array $yes, string $moved) {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 60, ['name' => 'მანიკური']);
    clinicDoctor($shop, [$service], ['name' => 'ნიკა ბერიძე']);
    $chat = chatWith($shop, [[false, 'ოთხშაბათს 12:00-ზე მანიკური, ელენე 599050006']]);
    $say = function (bool $fromShop, string $text) use ($chat): void {
        $chat->update(['messages' => [...$chat->messages, ['author' => $fromShop ? 'Shop' : 'Ana', 'fromShop' => $fromShop, 'text' => $text, 'time' => null]]]);
    };
    $visits = fn (): array => inShop($shop, fn (): array => Appointment::query()->get()->map(fn (Appointment $visit): string => ClinicTime::local($shop, $visit->starts_at)->format('Y-m-d H:i'))->all());
    $say(true, perform($shop, $chat, chatAction('book', ['service' => 'მანიკური', 'date' => '2026-12-16', 'time' => '12:00', 'name' => 'ელენე', 'phone' => '599050006']))['reply']);
    $say(false, $asked);
    $answer = perform($shop, $chat, chatAction('move', ['visit' => 1]));

    // Already moved at the first request, or once they say yes to the day and time they were told.
    if ($told !== '') {
        expect($visits())->toBe(['2026-12-16 12:00']);
        $say(true, $told);
        $say(false, 'კი');
        perform($shop, $chat, chatAction('move', $yes));
    } else {
        expect($answer['reply'])->toContain('moved')->toContain('16:00');
    }

    expect($visits())->toBe([$moved]);
})->with([
    'only the hour: the day of the visit' => ['უკაცრავად, შეიძლება 16:00-ზე გადავიტანოთ?', '', [], '2026-12-16 16:00'],
    'the same hour on several days' => ['სხვა დროს გადავიტანოთ?', 'სამშაბათს 15 დეკემბერს 16:00-ზე თავისუფალია. გადავიტანოთ?', ['visit' => 1, 'date' => '2026-12-15', 'time' => '16:00'], '2026-12-15 16:00'],
    'the same, with only the visit given back' => ['სხვა დროს გადავიტანოთ?', 'სამშაბათს 15 დეკემბერს 16:00-ზე თავისუფალია. გადავიტანოთ?', ['visit' => 1], '2026-12-15 16:00'],
]);

it('knows a service whose name the model wrote with a few Latin letters', function () {
    [, $shop] = bookingClinic();
    $inside = clinicService($shop, 90, ['name' => 'სალონის წმენდა']);
    $wash = clinicService($shop, 45, ['name' => 'გარე რეცხვა']);
    clinicDoctor($shop, [$inside, $wash], ['name' => 'Nika']);

    perform($shop, chatOf($shop, 'ხვალ 10:00-ზე, ვანო 599020318'), chatAction('book', ['service' => 'სalონის წმენდა', 'also_services' => ['გარე რეცხვა'], 'date' => '2026-12-15', 'time' => '10:00', 'name' => 'ვანო', 'phone' => '599020318']));

    expect(inShop($shop, fn (): int => Appointment::query()->count()))->toBe(2);
});

it('books with a specialist whose name the model wrote in the other alphabet', function (string $profile, string $written) {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 60, ['name' => 'Lash extensions']);
    clinicDoctor($shop, [$service], ['name' => $profile]);
    clinicDoctor($shop, [$service], ['name' => 'Salome Kiknadze']);

    perform($shop, chatOf($shop, 'ხვალ 12:00-ზე, ელენე 599200202'), chatAction('book', ['service' => 'Lash extensions', 'doctor' => $written, 'date' => '2026-12-15', 'time' => '12:00', 'name' => 'ელენე', 'phone' => '599200202']));

    expect(inShop($shop, fn (): ?string => Appointment::query()->with('doctor')->sole()->doctor?->name))->toBe($profile);
})->with([
    'Latin profile' => ['Nika Beridze', 'ნიკა ბერიძე'],
    'Georgian profile' => ['თამარ კაპანაძე', 'Tamar Kapanadze'],
]);

it('books only the new service when they changed their mind, and both when they want both', function (string $second, array $booked) {
    [, $shop] = bookingClinic();
    $nails = clinicService($shop, 60, ['name' => 'მანიკური']);
    $gel = clinicService($shop, 90, ['name' => 'გელ-ლაქი']);
    clinicDoctor($shop, [$nails, $gel], ['name' => 'Nika']);
    $chat = chatWith($shop, [[false, 'მანიკური მინდა ხვალ 13:00-ზე'], [true, '13:00 თავისუფალია. ჩაგწეროთ?'], [false, $second], [true, '13:00 თავისუფალია. სახელი და ნომერი მომწერეთ.'], [false, 'ნინი 599040003']]);

    perform($shop, $chat, chatAction('book', ['service' => 'გელ-ლაქი', 'also_services' => ['მანიკური'], 'date' => '2026-12-15', 'time' => '13:00', 'name' => 'ნინი', 'phone' => '599040003']));

    expect(inShop($shop, fn (): array => Appointment::query()->orderBy('starts_at')->pluck('service_name')->all()))->toBe($booked);
})->with([
    'instead' => ['არა, გელ-ლაქი იყოს იგივე დროს', ['გელ-ლაქი']],
    'as well' => ['გელ-ლაქიც მინდა', ['გელ-ლაქი', 'მანიკური']],
]);

it('says that the asked day is full when the reply only offers other days', function (string $locale, string $reply, bool $adds, string $sentence = '') {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 60, ['name' => 'Haircut']);
    $doctor = clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $tomorrow = ClinicTime::addDays(ClinicTime::today($shop), 1);

    foreach (range(10, 17) as $hour) {
        clinicVisit($doctor, "{$tomorrow} {$hour}:00", 60);
    }

    $offer = perform($shop, chatOf($shop, 'xval tu aris adgilebi'), chatAction('find_times', ['service' => 'Haircut', 'date' => $tomorrow]));
    $said = inShop($shop, fn (): string => app(ClinicBooking::class)->sayingDayIsFull($reply, $offer, $shop, $locale));

    expect($offer['nothingOn'])->toBe($tomorrow)
        ->and($offer['feedback'])->toContain('Begin your answer by saying so')
        ->and($said)->toBe($adds ? $sentence.' '.$reply : $reply);
})->with([
    'ka, left out' => ['ka', 'ზეგ 11:00 და 13:30 გვაქვს თავისუფალი. რომელი გირჩევნიათ?', true, 'ხვალ ამ სერვისზე თავისუფალი დრო არ გვაქვს.'],
    'en, left out' => ['en', 'The day after tomorrow 11:00 and 13:30 are free.', true, 'There are no free times for this tomorrow.'],
    'ru, left out' => ['ru', 'Послезавтра свободно в 11:00 и 13:30.', true, 'Завтра на эту услугу свободного времени нет.'],
    'ka, already said' => ['ka', 'ხვალ თავისუფალი დრო არ არის. ზეგ 11:00 შეგიძლიათ.', false],
    'en, already said' => ['en', 'Nothing is free tomorrow. The day after, 11:00 is free.', false],
]);

it('adds nothing about the day when it has free times', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 60, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $offer = perform($shop, chatOf($shop, 'xval'), chatAction('find_times', ['service' => 'Haircut', 'date' => ClinicTime::addDays(ClinicTime::today($shop), 1)]));

    expect($offer['nothingOn'])->toBeNull()
        ->and(inShop($shop, fn (): string => app(ClinicBooking::class)->sayingDayIsFull('11:00 is free.', $offer, $shop, 'en')))->toBe('11:00 is free.');
});

it('looks at the day the words name, whatever the model made of them', function (array $texts, array $action, array $days) {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);

    // Monday, 14 December; Sundays are closed.
    $offer = perform($shop, chatWith($shop, $texts), chatAction('find_times', ['service' => 'Haircut', ...$action]));

    expect(array_values(array_unique(array_column($offer['options'], 'date'))))->toBe($days);
})->with([
    'tomorrow read as the day after' => [[[false, 'xval tu aris']], ['date' => '2026-12-16'], ['2026-12-15']],
    'a typo and no date from the model' => [[[false, 'xvla gaqvt adgili?']], [], ['2026-12-15']],
    'Wednesday in Latin letters read as Saturday' => [[[false, 'otxshabats minda']], ['date' => '2026-12-19'], ['2026-12-16']],
    'a day of the month in words' => [[[false, 'ოცდაორ დეკემბერს']], ['date' => '2026-12-20'], ['2026-12-22']],
    'not tomorrow but the day after' => [[[false, 'xval ver movdivar, zeg?']], ['date' => '2026-12-15'], ['2026-12-16']],
    'not tomorrow, no other day' => [[[false, 'xval ver movdivar']], ['date' => '2026-12-15'], ['2026-12-16', '2026-12-17']],
    'one of two days' => [[[false, 'ხუთშაბათს ან შაბათს']], ['date' => '2026-12-17'], ['2026-12-17', '2026-12-19']],
    'next week' => [[[false, 'შემდეგ კვირაში']], ['date' => '2026-12-15'], ['2026-12-21', '2026-12-22']],
    'the day said before the service' => [[[false, 'zeg tavisufali xart?'], [true, 'Which service?'], [false, 'Haircut']], ['date' => '2026-12-15'], ['2026-12-16']],
]);

it('says that none of several days is free, without naming one of them alone', function () {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    TimeOff::withoutGlobalScopes()->create(['shop_id' => $shop->id, 'doctor_id' => null, 'reason' => 'holiday', 'starts_at' => '2026-12-14 20:00:00', 'ends_at' => '2026-12-16 20:00:00']);

    $offer = perform($shop, chatOf($shop, 'ხვალ ან ზეგ გაქვთ?'), chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-15']));

    expect($offer['feedback'])->toContain('Nothing is free on the days they asked for (2026-12-15, 2026-12-16)')
        ->and($offer['nothingOn'])->toBeNull()
        ->and($offer['options'][0]['date'])->toBe('2026-12-17');
});

it('looks after the offered days when they ask for another day', function (string $text, array $days) {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatWith($shop, [[false, 'xval gaqvt?'], [true, 'Tuesday, 15 December: 10:00, 13:00. Which one?'], [false, $text]]);
    inShop($shop, fn () => Cache::put('clinic-offer:'.$chat->id, ['service' => $service->id, 'options' => [['date' => '2026-12-15', 'time' => '10:00', 'doctor' => 1, 'name' => 'Nika'], ['date' => '2026-12-15', 'time' => '13:00', 'doctor' => 1, 'name' => 'Nika']]], now()->addDay()));

    $offer = perform($shop, $chat, chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-14']));

    expect(array_values(array_unique(array_column($offer['options'], 'date'))))->toBe($days);
})->with([
    ['sxva dges tu aris?', ['2026-12-16', '2026-12-17']],
    ['სხვა დღე არ გაქვთ?', ['2026-12-16', '2026-12-17']],
    ['is there another day?', ['2026-12-16', '2026-12-17']],
    ['а в другой день?', ['2026-12-16', '2026-12-17']],
]);

it('books the time they were told on one day when it is also free on another', function (string $offer, string $answer) {
    [, $shop] = bookingClinic();
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    $doctor = clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatWith($shop, [[false, 'ხვალ ან ზეგ'], [true, $offer], [false, '17:00 iyos'], [true, $answer], [false, 'Ana Lee 599 11 22 33']]);
    $option = fn (string $date, string $time): array => ['date' => $date, 'time' => $time, 'doctor' => $doctor->id, 'name' => 'Nika'];
    inShop($shop, fn () => Cache::put('clinic-offer:'.$chat->id, ['service' => $service->id, 'options' => [$option('2026-12-15', '16:00'), $option('2026-12-15', '17:00'), $option('2026-12-16', '16:00'), $option('2026-12-16', '17:00')]], now()->addDay()));

    $outcome = perform($shop, $chat, chatAction('book', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '17:00', 'name' => 'Ana Lee', 'phone' => '599112233']));

    expect($outcome['feedback'])->toBeNull()->and($outcome['reply'])->toContain('Tuesday, 15 December')->toContain('17:00');
})->with([
    'the last message names no day' => ['Tuesday, 15 December: 16:00, 17:00. Which one?', 'Fine, 17:00. Your name and number?'],
    'a comma after the weekday' => ['სამშაბათს, 15 დეკემბერს: 16:00, 17:00.', 'კარგი, სამშაბათს, 15 დეკემბერს 17:00-ზე. სახელი და ნომერი?'],
    'no weekday' => ['15 დეკემბერს 16:00 ან 17:00.', '15 დეკემბერს 17:00-ზე. სახელი და ნომერი?'],
]);

it('never shows or offers to change visits that only share the phone number, and hands over', function () {
    [, $shop] = bookingClinic(['max_upcoming_per_patient' => 1]);
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    $doctor = clinicDoctor($shop, [$service], ['name' => 'Nika']);
    clinicVisit($doctor, '2026-12-17 10:00', 30, ['patient_phone' => '+995599112233', 'service_name' => 'Secret']);

    $outcome = perform($shop, chatOf($shop, 'tomorrow 14:00, Ana Lee 599 11 22 33'), chatAction('book', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '14:00', 'name' => 'Ana Lee', 'phone' => '599112233']));

    expect($outcome['reply'])->toContain('on this phone number')->not->toContain('Secret')->not->toContain('cancel or move')
        ->and($outcome['handoff'])->toBe(HandoffReason::Requested);
});

it('names the chat’s own visits when they already have the most allowed', function () {
    [, $shop] = bookingClinic(['max_upcoming_per_patient' => 1]);
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    $doctor = clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'tomorrow 14:00, Ana Lee 599 11 22 33');
    clinicVisit($doctor, '2026-12-17 10:00', 30, ['chat_conversation_id' => $chat->id, 'service_name' => 'Haircut']);
    clinicVisit($doctor, '2026-12-10 10:00', 30, ['chat_conversation_id' => $chat->id, 'service_name' => 'Old one']);

    $outcome = perform($shop, $chat, chatAction('book', ['service' => 'Haircut', 'date' => '2026-12-15', 'time' => '14:00', 'name' => 'Ana Lee', 'phone' => '599112233']));

    expect($outcome['reply'])->toContain('Haircut, Thursday, 17 December, 10:00')->not->toContain('Old one');
});

it('says the limit at once when they ask for free times, but still finds times for moving a visit', function () {
    [, $shop] = bookingClinic(['max_upcoming_per_patient' => 1]);
    $service = clinicService($shop, 30, ['name' => 'Haircut']);
    $doctor = clinicDoctor($shop, [$service], ['name' => 'Nika']);
    $chat = chatOf($shop, 'one more haircut on Saturday');
    clinicVisit($doctor, '2026-12-17 10:00', 30, ['chat_conversation_id' => $chat->id, 'service_id' => $service->id, 'service_name' => 'Haircut']);
    $find = chatAction('find_times', ['service' => 'Haircut', 'date' => '2026-12-19']);

    expect(perform($shop, $chat, $find))->reply->toContain('Haircut, Thursday, 17 December, 10:00')->feedback->toBeNull();

    $chat->update(['messages' => [['author' => 'Ana', 'fromShop' => false, 'text' => 'can I move it to Saturday?', 'time' => null]]]);

    expect(perform($shop, $chat->refresh(), $find)['options'])->not->toBeEmpty();
});
