<?php

use App\Support\ChatEval\ChatEvalChecker;
use App\Support\ChatEval\ChatEvalResult;
use App\Support\ChatEval\ChatEvalScenarios;
use App\Support\ChatEval\Expect;
use Carbon\CarbonImmutable;

/*
| The saved AI chat scenarios (tests/Eval/scenarios): only their shape is checked here. The AI is never called;
| `php artisan chat:eval` is what runs them.
*/

it('loads every scenario file and finds scenarios', function () {
    expect(ChatEvalScenarios::all())->not->toBeEmpty();
});

it('gives every scenario a unique id', function () {
    $ids = array_column(ChatEvalScenarios::all(), 'id');

    expect(array_diff_assoc($ids, array_unique($ids)))->toBeEmpty();
});

it('has only well-formed scenarios', function () {
    $problems = array_merge(...array_map(ChatEvalScenarios::problems(...), ChatEvalScenarios::all()));

    expect($problems)->toBeEmpty();
});

it('covers every business kind it can talk to', function () {
    $businesses = array_unique(array_column(ChatEvalScenarios::all(), 'business'));

    expect($businesses)->toContain('clinic', 'shop', 'responder', 'appointments:auto', 'appointments:pets');
});

it('spots a malformed scenario', function () {
    $problems = ChatEvalScenarios::problems(['id' => 'x', 'business' => 'zoo', 'language' => 'fr', 'turns' => [], 'expect' => [['rule' => 'nope']]]);

    expect($problems)->toHaveCount(4);
});

it('runs the checks against a finished chat', function () {
    $row = ['id' => 1, 'doctor_id' => 1, 'doctor' => 'Nika', 'service' => 'Oil change', 'minutes' => 30, 'date' => '2027-02-10', 'time' => '15:00', 'end' => '15:30', 'weekday' => 3, 'day' => 1, 'name' => 'Giorgi', 'phone' => '+995599123456', 'status' => 'confirmed'];
    $result = new ChatEvalResult([['buyer' => 'hi', 'replies' => ['You are booked.']]], [$row], [$row], [], null, null, CarbonImmutable::parse('2027-02-09 10:00'));
    $checker = new ChatEvalChecker;

    expect($checker->run(Expect::appointments(['service' => '^oil change$', 'day' => 1, 'time' => '15:00']), $result))->toBeNull()
        ->and($checker->run(Expect::noAppointments(['weekday' => 7]), $result))->toBeNull()
        ->and($checker->run(Expect::noAppointments(), $result))->toBeString()
        ->and($checker->run(Expect::totalMinutes(30), $result))->toBeNull()
        ->and($checker->run(Expect::noOverlap(), $result))->toBeNull()
        ->and($checker->run(Expect::reply('booked'), $result))->toBeNull()
        ->and($checker->run(Expect::noReply('booked'), $result))->toBeString()
        ->and($checker->run(Expect::handoff(false), $result))->toBeNull()
        ->and($checker->run(Expect::noLatinWords(), $result))->toBeString()
        ->and($checker->run(Expect::noLatinWords(['You', 'are', 'booked']), $result))->toBeNull();
});

it('ignores the business names in the English-word check and reads a handed-over order', function () {
    $draft = ['phone' => '+995577123456', 'city' => null, 'address' => null, 'items' => [['productId' => 1, 'name' => 'თეთრი კეტები', 'size' => '39', 'color' => null, 'quantity' => 1]]];
    $result = new ChatEvalResult([['buyer' => 'hi', 'replies' => ['Вам пишет автоответчик «EVAL barbershop»']]], [], [], [], 'person', 'order_ready', CarbonImmutable::parse('2027-02-09 10:00'), [], ['EVAL barbershop'], $draft);
    $checker = new ChatEvalChecker;

    expect($checker->run(Expect::noLatinWords(), $result))->toBeNull()
        ->and($checker->run(Expect::orderHandedOver(['item' => 'კეტ', 'size' => '39', 'phone' => '577123456']), $result))->toBeNull()
        ->and($checker->run(Expect::orderHandedOver(['size' => '40']), $result))->toBeString();
});
