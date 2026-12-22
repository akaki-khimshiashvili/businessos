<?php

use App\Enums\AppointmentKind;
use App\Enums\HandoffReason;
use App\Models\Appointment;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Services\Assistant\AppointmentsPrompt;
use App\Services\Assistant\ClinicBooking;
use App\Services\Assistant\ClinicPrompt;
use App\Services\Assistant\PatientName;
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
    $minutes = collect($offer['times'])->reject(fn (string $time): bool => $time === '10:20')->map(fn (string $time): int => (int) substr($time, 0, 2) * 60 + (int) substr($time, 3))->sort()->values();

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

    expect($third['handoff'])->toBeNull()->and($third['reply'])->toContain('already have 2 upcoming visits');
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
