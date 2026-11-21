<?php

use App\Support\Money;

it('parses typed and spreadsheet GEL amounts into tetri', function (mixed $input, int $tetri) {
    expect(Money::parse($input))->toBe($tetri);
})->with([
    ['25', 2500],
    ['25.5', 2550],
    ['25,50', 2550],
    ['25,5', 2550],
    ['1 250', 125000],
    ['1,250', 125000],
    ['1 250,00', 125000],
    ['1,250.00', 125000],
    ['1.250,00', 125000],
    ['₾ 69', 6900],
    ['69 ₾', 6900],
    ['69 ლარი', 6900],
    ['0', 0],
    [25, 2500],
    [25.5, 2550],
    [19.99, 1999],
]);

it('rejects values that are not prices', function (mixed $input) {
    expect(Money::parse($input))->toBeNull();
})->with([
    [''],
    ['abc'],
    ['-5'],
    [-5],
    [null],
    [[]],
]);

it('formats tetri for form inputs', function () {
    expect(Money::toInput(2500))->toBe('25')
        ->and(Money::toInput(2550))->toBe('25.50')
        ->and(Money::toInput(0))->toBe('0')
        ->and(Money::toInput(null))->toBe('');
});
