<?php

use App\Support\Dates;
use Carbon\CarbonImmutable;
use Tests\TestCase;

uses(TestCase::class);

it('gives the plain Georgian month name for headings', function () {
    app()->setLocale('ka');

    expect(Dates::monthYear(CarbonImmutable::parse('2026-11-01')))->toBe('ნოემბერი 2026')
        ->and(Dates::monthName(CarbonImmutable::parse('2026-03-15')))->toBe('მარტი');
});

it('gives English month names in English', function () {
    app()->setLocale('en');

    expect(Dates::monthYear(CarbonImmutable::parse('2026-11-01')))->toBe('November 2026');
});
