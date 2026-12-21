<?php

use App\Services\Catalog\ImportColumnGuesser;

it('maps English headers', function () {
    expect((new ImportColumnGuesser)->guess(['Product name', 'SKU', 'Size', 'Colour', 'Qty', 'Price', 'Cost price']))->toBe([
        'cost_price' => 6,
        'group' => null,
        'category' => null,
        'description' => null,
        'sku' => 1,
        'size' => 2,
        'color' => 3,
        'stock' => 4,
        'sell_price' => 5,
        'name' => 0,
    ]);
});

it('maps Georgian headers', function () {
    $mapping = (new ImportColumnGuesser)->guess(['დასახელება', 'ზომა', 'ფერი', 'რაოდენობა', 'ფასი', 'თვითღირებულება']);

    expect($mapping)->toMatchArray(['name' => 0, 'size' => 1, 'color' => 2, 'stock' => 3, 'sell_price' => 4, 'cost_price' => 5, 'sku' => null]);
});

it('maps Russian headers', function () {
    $mapping = (new ImportColumnGuesser)->guess(['Артикул', 'Наименование', 'Размер', 'Цвет', 'Остаток', 'Цена', 'Себестоимость']);

    expect($mapping)->toMatchArray(['sku' => 0, 'name' => 1, 'size' => 2, 'color' => 3, 'stock' => 4, 'sell_price' => 5, 'cost_price' => 6]);
});

it('falls back to the first free column for the name', function () {
    expect((new ImportColumnGuesser)->guess(['Model', 'Price'])['name'])->toBe(0);
});
