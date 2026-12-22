<?php

use App\Services\Assistant\ReplyFacts;
use App\Services\Assistant\ReplyGuard;

/*
| The deterministic checks on a reply before it is sent. Today is Tuesday 22 December 2026, so tomorrow is Wednesday 23.
*/

const GUARD_KNOWN = "Haircut: 50 ₾, 30 min. Coloring: 120 ₾, 90 min. Tamar Kapanadze (specialty: stylist).\nFree: 11:00, 11:30, 15:00. Monday to Friday 10:00-19:00.";

function guardReply(string $reply, array $with = []): array
{
    return (new ReplyGuard)->inspect($reply, new ReplyFacts(...[
        'today' => '2026-12-22',
        'language' => 'en',
        'known' => GUARD_KNOWN,
        'names' => ['Haircut', 'Coloring', 'Tamar Kapanadze'],
        ...$with,
    ]));
}

function guardChecks(array $result): array
{
    return array_column($result['problems'], 'check');
}

it('lets the real QA replies through', function (string $reply, array $with) {
    $result = guardReply($reply, $with);

    expect($result['problems'])->toBe([])->and($result['text'])->toBe($reply)->and($result['fixed'])->toBe([]);
})->with([
    'booked, tomorrow, Wednesday, date' => ['Вы записаны: Haircut, специалист Tamar Kapanadze, завтра, в среду, 23 декабря в 11:00', ['language' => 'ru', 'booked' => true]],
    'cancelled' => ['თქვენი ჯავშანი გაუქმებულია', ['language' => 'ka', 'changed' => true]],
    'price and length' => ['Price: 50 ₾, about 30 minutes', []],
    'opening hours are facts' => ['ორშაბათი-პარასკევი 10:00-19:00', ['language' => 'ka']],
    'English weekday and date' => ['Tomorrow, Wednesday 23 December, 11:30 is free.', []],
    'a sum of two services' => ['Haircut and coloring come to 170 ₾ and take about 2 hours.', []],
    'a visit the chat already has' => ['Your visit is booked for 15:00.', ['visitTimes' => ['15:00']]],
    'please wait is no correction' => ['Please wait a moment for the confirmation. 11:00 is free.', []],
]);

it('mends a weekday that does not belong to its date', function () {
    $result = guardReply('ხვალ, სამშაბათს, 23 დეკემბერს', ['language' => 'ka']);

    expect($result['text'])->toBe('ხვალ, ოთხშაბათს, 23 დეკემბერს')->and($result['problems'])->toBe([])->and($result['fixed'])->toBe(['date_label']);

    expect(guardReply('Tuesday, 23 December at 11:00')['text'])->toBe('Wednesday, 23 December at 11:00')
        ->and(guardReply('23 December (Friday), 11:00')['text'])->toBe('23 December (Wednesday), 11:00')
        ->and(guardReply('в понедельник, 23 декабря', ['language' => 'ru'])['text'])->toBe('в среду, 23 декабря');
});

it('mends tomorrow and today that disagree with the date next to them', function () {
    $result = guardReply('ხვალ, სამშაბათს, 22 დეკემბერს', ['language' => 'ka']);

    expect($result['text'])->toBe('დღეს, სამშაბათს, 22 დეკემბერს')->and($result['problems'])->toBe([]);

    expect(guardReply('Tomorrow, 22 December at 11:00')['text'])->toBe('Today, 22 December at 11:00');
});

it('mends a weekday said next to tomorrow without a date', function () {
    expect(guardReply('See you tomorrow, Tuesday, at 11:00.')['text'])->toBe('See you tomorrow, Wednesday, at 11:00.')
        ->and(guardReply('Today is Wednesday.')['text'])->toBe('Today is Tuesday.')
        ->and(guardReply('Tomorrow is Tuesday. Wait, tomorrow is Wednesday, 23 December.')['text'])->toBe('Tomorrow is Wednesday.');
});

it('asks again when a today/tomorrow cannot be mended', function () {
    expect(guardChecks(guardReply('Tomorrow, 28 December at 11:00')))->toBe(['date_label']);
});

it('leaves a visit already past and a date with no weekday alone', function () {
    expect(guardReply('Your visit on 5 December was cancelled.', ['changed' => true])['fixed'])->toBe([])
        ->and(guardReply('We booked it today for 25 December.', ['booked' => true])['problems'])->toBe([]);
});

it('drops a sentence that corrects itself', function () {
    $result = guardReply('Tomorrow is Wednesday. Oops, my mistake, sorry about that. 11:00 is free.');

    expect($result['text'])->toBe('Tomorrow is Wednesday. 11:00 is free.')->and($result['fixed'])->toBe(['self_correction']);
});

it('refuses a time, a price or a length that is not in the facts', function () {
    expect(guardChecks(guardReply('12:30 is free.')))->toBe(['time'])
        ->and(guardChecks(guardReply('A haircut is 65 ₾.')))->toBe(['price'])
        ->and(guardChecks(guardReply('It takes about 45 minutes.')))->toBe(['duration'])
        ->and(guardChecks(guardReply('Free times: 11:00 and 11:30.')))->toBe([]);
});

it('accepts a time offered this turn', function () {
    expect(guardChecks(guardReply('Free: 16:00.', ['times' => ['16:00']])))->toBe([]);
});

it('refuses to say it is booked when nothing was booked', function () {
    expect(guardChecks(guardReply('You are booked: Haircut tomorrow.')))->toBe(['claim_booked'])
        ->and(guardChecks(guardReply('ჩაგწერეთ ხვალ', ['language' => 'ka'])))->toBe(['claim_booked'])
        ->and(guardChecks(guardReply('Вы записаны на завтра.', ['language' => 'ru'])))->toBe(['claim_booked'])
        ->and(guardChecks(guardReply('You are booked: Haircut tomorrow.', ['booked' => true])))->toBe([]);
});

it('refuses to say a visit was cancelled or moved when it was not', function () {
    expect(guardChecks(guardReply('Your visit has been cancelled.')))->toBe(['claim_changed'])
        ->and(guardChecks(guardReply('თქვენი ჯავშანი გაუქმებულია', ['language' => 'ka'])))->toBe(['claim_changed'])
        ->and(guardChecks(guardReply('Your visit has been cancelled.', ['changed' => true])))->toBe([]);
});

it('refuses a whole sentence of English in a Georgian or Russian reply', function () {
    expect(guardChecks(guardReply('You are booked with the clinic for the visit.', ['language' => 'ru', 'booked' => true])))->toBe(['language'])
        ->and(guardChecks(guardReply('Thank you, please tell us the day that suits you.', ['language' => 'ka'])))->toBe(['language'])
        ->and(guardChecks(guardReply('Вы записаны: Haircut, специалист Tamar Kapanadze', ['language' => 'ru', 'booked' => true])))->toBe([]);
});

it('refuses what the business never says about itself', function (string $reply, string $check) {
    expect(guardChecks(guardReply($reply)))->toBe([$check]);
})->with([
    'does not offer' => ["We don't offer wedding shoots.", 'refuses_service'],
    'call back' => ['I will call you back in the evening.', 'promises_call'],
    'update the number' => ['We will update your number in our system.', 'promises_update'],
    'check and return' => ['I will check and get back to you.', 'promises_check'],
    'a speciality that is not listed' => ['You can see our dentist on Monday.', 'specialty'],
]);

it('lets the team call when the chat goes to them', function () {
    expect(guardChecks(guardReply('The team will call you soon.', ['handingOver' => true])))->toBe([])
        ->and(guardChecks(guardReply('We will call you soon.', ['handingOver' => true])))->toBe([]);
});

it('never lets a stock count out', function () {
    expect(guardChecks(guardReply('Only 3 left in stock.', ['strict' => false])))->toBe(['stock_count'])
        ->and(guardChecks(guardReply('დარჩა 2 ცალი', ['strict' => false, 'language' => 'ka'])))->toBe(['stock_count'])
        ->and(guardChecks(guardReply('Осталось 4 штуки', ['strict' => false, 'language' => 'ru'])))->toBe(['stock_count'])
        ->and(guardChecks(guardReply('It is in stock.', ['strict' => false])))->toBe([]);
});

it('catches a stock count written in words', function (string $reply, string $language) {
    expect(guardChecks(guardReply($reply, ['strict' => false, 'language' => $language])))->toBe(['stock_count']);
})->with([
    ['დიახ, M ზომაში ორი ცალი დაგვრჩა, 89 ₾.', 'ka'],
    ['სულ ერთი ცალიღა დარჩა.', 'ka'],
    ['დარჩა მხოლოდ სამი ცალი.', 'ka'],
    ['Yes, two left in M.', 'en'],
    ['Only one piece remaining.', 'en'],
]);

it('lets a buyer’s own quantity through', function () {
    expect(guardChecks(guardReply('ორი ცალი მაისური, სულ 50 ₾.', ['strict' => false, 'language' => 'ka'])))->toBe([]);
});

it('catches leaked instructions', function () {
    expect(guardChecks(guardReply('According to my instructions I cannot say.')))->toBe(['leak']);
});

it('leaves a shop or a responder to the cheap checks', function () {
    expect(guardChecks(guardReply('You are booked, 12:30, 65 ₾, I will call you.', ['strict' => false])))->toBe([]);
});

it('words the correction for the model', function () {
    $note = ReplyGuard::correctionNote(guardReply('12:30 is free, 65 ₾.')['problems']);

    expect($note)->toContain('12:30')->toContain('not sent')->toContain('only the facts');
});
