<?php

use App\Enums\Plan;
use App\Services\Sms\Segments;
use App\Support\Redactor;
use App\Support\SmsNumber;

it('turns Georgian mobile numbers of every shape into 995 and nine digits', function (?string $typed) {
    expect(SmsNumber::forGeorgia($typed))->toBe(995555123456);
})->with([
    '+995 555 12 34 56',
    '995555123456',
    '555123456',
    '555-12-34-56',
    '(555) 12 34 56',
    '00995 555 123 456',
    '+995-555-123-456',
    ' 555 123 456 ',
    '+995555123456',
]);

it('gives no number for anything but a Georgian mobile', function (?string $typed) {
    expect(SmsNumber::forGeorgia($typed))->toBeNull();
})->with([
    'null' => [null],
    'empty' => [''],
    'letters' => ['abc'],
    'landline Tbilisi' => ['+995 32 2 123 456'],
    'landline short' => ['322123456'],
    'foreign' => ['+44 7700 900123'],
    'russia' => ['+7 912 345 67 89'],
    'too short' => ['55512345'],
    'too long' => ['+995 555 123 4567'],
    'not 5' => ['+995 455 123 456'],
    'double country' => ['995995555123456'],
    'plus only' => ['+'],
]);

it('counts Georgian text as UCS-2 with 70 characters, or 67 per part', function () {
    $seventy = str_repeat('ა', 70);

    expect(Segments::isGsm7($seventy))->toBeFalse()
        ->and(Segments::count($seventy))->toBe(1)
        ->and(Segments::count($seventy.'ა'))->toBe(2)
        ->and(Segments::count(str_repeat('ა', 134)))->toBe(2)
        ->and(Segments::count(str_repeat('ა', 135)))->toBe(3)
        ->and(Segments::length('ა1'))->toBe(2);
});

it('counts plain Latin text as GSM-7 with 160 characters, or 153 per part', function () {
    expect(Segments::count(str_repeat('a', 160)))->toBe(1)
        ->and(Segments::count(str_repeat('a', 161)))->toBe(2)
        ->and(Segments::count(str_repeat('a', 306)))->toBe(2)
        ->and(Segments::count(str_repeat('a', 307)))->toBe(3)
        ->and(Segments::length('a€'))->toBe(3)
        ->and(Segments::count('a ა'))->toBe(1)
        ->and(Segments::count(''))->toBe(1);
});

it('scrubs an API key given as a query parameter', function () {
    $scrubbed = Redactor::scrub('cURL error 28 for https://api.ubill.dev/v1/sms/send?key=SECRET123&x=1 and (key=ABC)');

    expect($scrubbed)->not->toContain('SECRET123')->not->toContain('ABC')->toContain('key=[redacted]');
});

it('gives every booking plan a monthly text message allowance', function (Plan $plan, int $sms) {
    expect($plan->smsPerMonth())->toBe($sms);
})->with([
    [Plan::ClinicSolo, 1000], [Plan::ClinicPractice, 1000], [Plan::ClinicTeam, 1000], [Plan::ClinicCenter, 1000],
    [Plan::AppointmentsSolo, 1000], [Plan::AppointmentsTeam, 1000], [Plan::AppointmentsStudio, 1000], [Plan::AppointmentsNetwork, 1000],
]);
