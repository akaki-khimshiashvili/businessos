<?php

namespace App\Services\Catalog;

/**
 * Pre-selects which spreadsheet column feeds which product field, from header text in Georgian, English or Russian.
 */
class ImportColumnGuesser
{
    /**
     * Checked in this order, so "cost price" is claimed by cost before the generic "price" matches sell.
     *
     * @var array<string, list<string>>
     */
    private const KEYWORDS = [
        'cost_price' => ['cost', 'purchase', 'buy price', 'თვითღირ', 'შესყიდ', 'себестоим', 'закуп'],
        'sku' => ['sku', 'article', 'barcode', 'code', 'არტიკ', 'კოდი', 'артикул', 'код'],
        'size' => ['size', 'ზომა', 'размер'],
        'color' => ['color', 'colour', 'ფერი', 'цвет'],
        'stock' => ['stock', 'qty', 'quantity', 'inventory', 'მარაგ', 'რაოდენ', 'ნაშთ', 'количеств', 'остаток', 'наличие'],
        'sell_price' => ['price', 'sell', 'sale', 'ფასი', 'გასაყიდ', 'цена', 'стоимость'],
        'name' => ['name', 'product', 'title', 'item', 'დასახელ', 'სახელ', 'პროდუქ', 'ნივთ', 'название', 'наименование', 'товар'],
    ];

    /**
     * @param  list<string>  $headers
     * @return array<string, int|null>
     */
    public function guess(array $headers): array
    {
        $mapping = array_fill_keys(array_keys(self::KEYWORDS), null);
        $taken = [];

        foreach (self::KEYWORDS as $field => $keywords) {
            foreach ($headers as $index => $header) {
                if (isset($taken[$index])) {
                    continue;
                }

                $text = mb_strtolower($header);

                foreach ($keywords as $keyword) {
                    if (str_contains($text, $keyword)) {
                        $mapping[$field] = $index;
                        $taken[$index] = true;

                        continue 3;
                    }
                }
            }
        }

        // Nothing looked like a name: the first unclaimed column is the best bet.
        if ($mapping['name'] === null) {
            foreach (array_keys($headers) as $index) {
                if (! isset($taken[$index])) {
                    $mapping['name'] = $index;

                    break;
                }
            }
        }

        return $mapping;
    }
}
