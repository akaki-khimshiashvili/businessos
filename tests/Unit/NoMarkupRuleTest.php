<?php

use App\Rules\NoMarkup;
use Tests\TestCase;

uses(TestCase::class);

function noMarkupFailures(mixed $value): int
{
    $failures = 0;

    (new NoMarkup)->validate('name', $value, function () use (&$failures): void {
        $failures++;
    });

    return $failures;
}

it('accepts ordinary names, addresses and labels', function (string $value) {
    expect(noMarkupFailures($value))->toBe(0);
})->with(['Café & Co', "O'Neil", 'Tbilisi, 12/3', 'ნინო 💈', 'Hair & Beauty "Nino"', '10% off (today)']);

it('refuses markup, angle brackets and control characters', function (string $value) {
    expect(noMarkupFailures($value))->toBe(1);
})->with([
    '<script>window.__y=1</script>',
    '<img src=x onerror=window.__x=1>',
    'a<b',
    '5 > 3',
    "two\nlines",
    "tab\there",
    "bell\x07",
    "sep\u{2028}arator",
    "para\u{2029}graph",
]);

it('refuses a value that is not text', function () {
    expect(noMarkupFailures(['x']))->toBe(1);
});
