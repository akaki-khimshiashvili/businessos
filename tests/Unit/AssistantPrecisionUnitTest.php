<?php

use App\Services\Assistant\PatientName;
use App\Services\Assistant\ReplyFacts;
use App\Services\Assistant\ReplyGuard;

it('does not read a list of sizes as a stock count', function (string $reply) {
    $facts = new ReplyFacts(today: '2027-02-09', language: 'en', known: '', strict: false);
    $checks = collect(app(ReplyGuard::class)->inspect($reply, $facts)['problems'])->pluck('check')->all();

    expect($checks)->not->toContain('stock_count');
})->with([
    'Sorry, size 38 is sold out. We have sizes 37, 39 and 40 in stock.',
    'Sizes 37, 39 or 40 are in stock.',
]);

it('still catches a real stock count', function () {
    $facts = new ReplyFacts(today: '2027-02-09', language: 'en', known: '', strict: false);

    expect(collect(app(ReplyGuard::class)->inspect('Only 2 left in size 38.', $facts)['problems'])->pluck('check')->all())->toContain('stock_count');
});

it('keeps a Cyrillic name as the buyer wrote it when the model passed it on in another script', function () {
    expect(PatientName::asWritten('Anna Petrova', "Здравствуйте, хочу записаться\nАнна Петрова, 551223344"))->toBe('Анна Петрова')
        ->and(PatientName::asWritten('ანა პეტროვა', 'Анна Петрова, 551223344'))->toBe('Анна Петрова')
        ->and(PatientName::asWritten('Mark Jones', 'Mark Jones, 599123456'))->toBe('Mark Jones')
        ->and(PatientName::asWritten('Анна Петрова', 'Анна Петрова'))->toBe('Анна Петрова');
});
