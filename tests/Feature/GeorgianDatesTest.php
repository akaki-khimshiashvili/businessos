<?php

use App\Support\Dates;
use Carbon\CarbonImmutable;

it('writes weekdays and months in their plain Georgian form', function () {
    app()->setLocale('ka');
    $monday = CarbonImmutable::parse('2026-12-14')->locale('ka');

    expect($monday->translatedFormat('l, j F'))->toBe('ორშაბათი, 14 დეკემბერი')
        ->and($monday->translatedFormat('F Y'))->toBe('დეკემბერი 2026')
        ->and($monday->isoFormat('dddd'))->toBe('ორშაბათი')
        ->and(Dates::monthYear($monday))->toBe('დეკემბერი 2026');
});

it('changes a date’s ending when a sentence adds one', function (string $sentence, string $date, string $expected) {
    expect(__($sentence, ['date' => $date], 'ka'))->toBe($expected);
})->with([
    'until' => ['Until :date', '14 დეკემბერი', '14 დეკემბრამდე'],
    'from' => ['From :date', '3 თებერვალი', '3 თებერვლიდან'],
    'on' => ['Starts :date', '8 აგვისტო', 'იწყება 8 აგვისტოს'],
    'on, with the year' => ['Starts :date', '27 ნოემბერი 2027', 'იწყება 2027 წლის 27 ნოემბერს'],
    'no ending' => ['Delivered :date', '14 დეკემბერი', 'მიტანილია 14 დეკემბერი'],
]);

it('leaves English dates alone', function () {
    expect(__('Until :date', ['date' => '14 December'], 'en'))->toBe('Until 14 December')
        ->and(CarbonImmutable::parse('2026-12-14')->locale('en')->translatedFormat('l, j F'))->toBe('Monday, 14 December');
});
