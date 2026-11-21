<?php

use App\Enums\ExpenseFrequency;
use Carbon\CarbonImmutable;

it('steps each frequency forward', function (ExpenseFrequency $frequency, string $from, string $expected) {
    expect($frequency->next(CarbonImmutable::parse($from))->toDateString())->toBe($expected);
})->with([
    [ExpenseFrequency::Weekly, '2026-11-21', '2026-11-28'],
    [ExpenseFrequency::Monthly, '2026-11-05', '2026-12-05'],
    [ExpenseFrequency::Quarterly, '2026-11-05', '2027-02-05'],
    [ExpenseFrequency::Yearly, '2026-11-05', '2027-11-05'],
]);

it('never overflows into the next month and keeps the original day afterwards', function () {
    $jan31 = CarbonImmutable::parse('2027-01-31');

    $feb = ExpenseFrequency::Monthly->next($jan31, 31);
    $mar = ExpenseFrequency::Monthly->next($feb, 31);
    $apr = ExpenseFrequency::Monthly->next($mar, 31);

    expect($feb->toDateString())->toBe('2027-02-28')
        ->and($mar->toDateString())->toBe('2027-03-31')
        ->and($apr->toDateString())->toBe('2027-04-30');
});

it('converts each frequency to an average monthly cost', function () {
    expect(round(12000 * ExpenseFrequency::Weekly->monthlyFactor()))->toBe(52000.0)
        ->and(12000 * ExpenseFrequency::Quarterly->monthlyFactor())->toBe(4000.0)
        ->and(12000 * ExpenseFrequency::Yearly->monthlyFactor())->toBe(1000.0);
});
