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
    'abc',
]);

it('formats numbers for display', function () {
    expect(PhoneNormalizer::format('+995555123456'))->toBe('+995 555 12 34 56')
        ->and(PhoneNormalizer::format(null))->toBeNull();
});

it('accepts an explicit international number from a Georgian shop', function (string $input, string $expected) {
    expect(PhoneNormalizer::normalizeMobile($input, 'GE'))->toBe($expected);
})->with([
    ['+1 555 123 4567', '+15551234567'],
    ['0044 7911 123456', '+447911123456'],
]);

it('normalizes numbers of other countries with their calling code', function (string $input, string $country, ?string $expected) {
    expect(PhoneNormalizer::normalizeMobile($input, $country))->toBe($expected);
})->with([
    'US national' => ['(212) 555-0123', 'US', '+12125550123'],
    'US international' => ['+1 212 555 0123', 'US', '+12125550123'],
    'DE trunk zero' => ['0151 2345 6789', 'DE', '+4915123456789'],
    'DE double zero' => ['0049 151 23456789', 'DE', '+4915123456789'],
    'other country number' => ['+995 555 12 34 56', 'US', '+995555123456'],
    'too short' => ['12345', 'US', null],
    'too long' => ['+1234567890123456', 'US', null],
    'letters' => ['abc', 'DE', null],
]);

it('formats international numbers by their calling code', function () {
    expect(PhoneNormalizer::format('+12125550123'))->toBe('+1 2125550123')
        ->and(PhoneNormalizer::format('+4915123456789'))->toBe('+49 15123456789');
});
