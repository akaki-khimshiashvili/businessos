<?php

use App\Services\Auth\PhoneNormalizer;

it('normalizes Georgian mobile numbers to E.164', function (string $input) {
    expect(PhoneNormalizer::normalizeMobile($input))->toBe('+995555123456');
})->with([
    '555123456',
    '555 12 34 56',
    '555-12-34-56',
    '(555) 12-34-56',
    '995555123456',
    '+995555123456',
    '+995 555 12 34 56',
    '00995555123456',
]);

it('rejects numbers that are not Georgian mobiles', function (?string $input) {
    expect(PhoneNormalizer::normalizeMobile($input))->toBeNull();
})->with([
    null,
    '',
    '32 2 12 34 56',
    '322123456',
    '55512345',
    '5551234567',
    '+15551234567',
    'abc',
]);

it('formats numbers for display', function () {
    expect(PhoneNormalizer::format('+995555123456'))->toBe('+995 555 12 34 56')
        ->and(PhoneNormalizer::format(null))->toBeNull();
});
