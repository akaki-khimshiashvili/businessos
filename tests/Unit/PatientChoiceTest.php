<?php

use App\Services\Assistant\PatientChoice;

/**
 * @return array{date: string, time: string, doctor: int|null, name: string}
 */
function visitOption(string $date, string $time, ?int $doctor = 1, string $name = 'ნინო ბერიძე'): array
{
    return ['date' => $date, 'time' => $time, 'doctor' => $doctor, 'name' => $name];
}

function patientChose(string $text, array $chosen, array $options): bool
{
    return (new PatientChoice)->chose($text, $chosen, '2026-12-18', $options, collect($options)->pluck('time')->unique()->values()->all());
}

$monday = [visitOption('2026-12-21', '17:00'), visitOption('2026-12-21', '17:30'), visitOption('2026-12-21', '18:00')];

it('does not take a yes or a bare name and number as a choice among several times', function (string $text) use ($monday) {
    expect(patientChose($text, visitOption('2026-12-21', '17:00'), $monday))->toBeFalse();
})->with([
    'yes' => 'კი, მიწყობს',
    'yes in English' => 'yes that works',
    'yes in Russian' => 'Да, подходит',
    'name and number' => 'ლევან ბერიძე, 599123456',
    'spaced number' => 'ლევან, 599 12 34 56',
    'okay' => 'ok',
    'primary consultation in Georgian' => 'პირველადი კონსულტაცია, ლევან, 599123456',
    'Tuesday in Russian' => 'вторник, Левон 599123456',
    'address in Latin letters' => 'adresi? ლევან 599123456',
    'a number then a line break' => "ლევან, 599123456\n",
]);

it('takes a time, an hour or a word that points at one of them as a choice', function (string $text, string $time) use ($monday) {
    expect(patientChose($text, visitOption('2026-12-21', $time), $monday))->toBeTrue();
})->with([
    'the time' => ['17:30', '17:30'],
    'the time after a number on the line above' => ["ლევან, 599123456\n17:30", '17:30'],
    'the time with a dot' => ['17.30 მიწყობს', '17:30'],
    'only the hour' => ['6-ზე', '18:00'],
    'the hour in 24-hour form' => ['18-ზე', '18:00'],
    'the hour in words' => ['ექვსზე', '18:00'],
    'the hour in Latin letters' => ['5 saatze', '17:00'],
    'the hour in English' => ['six pm please', '18:00'],
    'the hour in Russian' => ['в шесть', '18:00'],
    'the second one' => ['მეორე', '17:30'],
    'the last one' => ['the last one', '18:00'],
    'the later one' => ['позже', '18:00'],
]);

it('does not take the wrong time for the chosen one', function () use ($monday) {
    expect(patientChose('17:30', visitOption('2026-12-21', '17:00'), $monday))->toBeFalse()
        ->and(patientChose('5-ზე', visitOption('2026-12-21', '17:30'), $monday))->toBeFalse();
});

it('does not mistake a phone number or a weekday for an hour', function () use ($monday) {
    expect(patientChose('ორშაბათს, 599180000', visitOption('2026-12-21', '18:00'), $monday))->toBeFalse()
        ->and(patientChose('ორშაბათს ათზე', visitOption('2026-12-21', '18:00'), $monday))->toBeFalse();
});

it('needs the day when the same time is offered on two days', function () {
    $options = [visitOption('2026-12-19', '15:00'), visitOption('2026-12-21', '15:00')];

    expect(patientChose('15:00', visitOption('2026-12-21', '15:00'), $options))->toBeFalse()
        ->and(patientChose('ორშაბათს', visitOption('2026-12-21', '15:00'), $options))->toBeTrue()
        ->and(patientChose('orshabats 15:00', visitOption('2026-12-21', '15:00'), $options))->toBeTrue()
        ->and(patientChose('21 დეკემბერს', visitOption('2026-12-21', '15:00'), $options))->toBeTrue()
        ->and(patientChose('ხვალ', visitOption('2026-12-19', '15:00'), $options))->toBeTrue()
        ->and(patientChose('Monday', visitOption('2026-12-21', '15:00'), $options))->toBeTrue()
        ->and(patientChose('шабатს', visitOption('2026-12-19', '15:00'), $options))->toBeFalse();
});

it('needs the doctor when the same time is offered with two doctors', function () {
    $options = [visitOption('2026-12-21', '12:00', 1, 'ნინო ბერიძე'), visitOption('2026-12-21', '12:00', 2, 'გიორგი მაისურაძე')];

    expect(patientChose('კი', visitOption('2026-12-21', '12:00', 1, 'ნინო ბერიძე'), $options))->toBeFalse()
        ->and(patientChose('ნინოსთან', visitOption('2026-12-21', '12:00', 1, 'ნინო ბერიძე'), $options))->toBeTrue()
        ->and(patientChose('გიორგისთან', visitOption('2026-12-21', '12:00', 2, 'გიორგი მაისურაძე'), $options))->toBeTrue()
        ->and(patientChose('გიორგისთან', visitOption('2026-12-21', '12:00', 1, 'ნინო ბერიძე'), $options))->toBeFalse();
});

it('takes agreeing to the only time offered as a choice', function () {
    expect(patientChose('კი', visitOption('2026-12-21', '17:00'), [visitOption('2026-12-21', '17:00')]))->toBeTrue();
});

it('needs the patient to have named the time when nothing was offered', function () {
    $choice = new PatientChoice;
    $chosen = visitOption('2026-12-21', '18:00');

    expect($choice->chose('ორშაბათს 18:00-ზე ჩამწერეთ, ანა 555123456', $chosen, '2026-12-18', null, []))->toBeTrue()
        ->and($choice->chose('ორშაბათს ექვს საათზე, ანა', $chosen, '2026-12-18', null, []))->toBeTrue()
        ->and($choice->chose('ორშაბათს საღამოს, ანა 555123456', $chosen, '2026-12-18', null, []))->toBeFalse();
});

it('works from the times the chat named when the offer itself is unknown', function () {
    $choice = new PatientChoice;
    $chosen = visitOption('2026-12-21', '17:00');

    expect($choice->chose('კი', $chosen, '2026-12-18', null, ['17:00', '17:30', '18:00']))->toBeFalse()
        ->and($choice->chose('17:00', $chosen, '2026-12-18', null, ['17:00', '17:30', '18:00']))->toBeTrue()
        ->and($choice->chose('კი', $chosen, '2026-12-18', null, ['17:00']))->toBeTrue();
});

it('does not read the service name as a word that points at one offer', function () {
    $monday = [visitOption('2026-12-21', '17:00'), visitOption('2026-12-21', '17:30')];
    $choice = new PatientChoice;

    expect($choice->chose('First consultation please, 599123456', visitOption('2026-12-21', '17:00'), '2026-12-18', $monday, ['17:00', '17:30'], 'First consultation'))->toBeFalse()
        ->and($choice->chose('the first one', visitOption('2026-12-21', '17:00'), '2026-12-18', $monday, ['17:00', '17:30'], 'First consultation'))->toBeTrue();
});

it('checks "the second one" and "the last one" against the order the times were written in', function () {
    $options = [visitOption('2026-12-21', '17:00'), visitOption('2026-12-21', '17:30'), visitOption('2026-12-21', '18:00')];
    $offered = ['17:00', '17:30', '18:00'];
    $choice = new PatientChoice;
    $says = fn (string $text, string $time): bool => $choice->chose($text, visitOption('2026-12-21', $time), '2026-12-18', $options, $offered);

    expect($says('მეორე ვარიანტი', '17:30'))->toBeTrue()
        ->and($says('მეორე ვარიანტი', '18:00'))->toBeFalse()
        ->and($says('the last one', '18:00'))->toBeTrue()
        ->and($says('the last one', '17:00'))->toBeFalse()
        ->and($says('первый', '17:00'))->toBeTrue()
        ->and($says('первый', '17:30'))->toBeFalse()
        ->and($says('позже', '18:00'))->toBeTrue();
});
