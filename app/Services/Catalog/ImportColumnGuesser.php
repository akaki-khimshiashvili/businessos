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
        // Shopify-style files: the same handle on every row of one product, the name only on the first.
        'group' => ['handle', 'parent sku', 'parent id', 'product id', 'item group', 'group id'],
        'category' => ['category', 'categories', 'კატეგორ', 'категор', 'department', 'product type', 'ტიპი', 'группа', 'раздел'],
        'description' => ['description', 'details', 'about', 'აღწერ', 'описание'],
        'sku' => ['sku', 'article', 'barcode', 'code', 'არტიკ', 'კოდი', 'артикул', 'код'],
        // A product's first option, whatever the shop sells: size, volume, weight… ("Model" only when the shop calls it that:
        // in other files a "Model" column is usually the product's name.)
        'size' => ['size', 'ზომა', 'размер', 'volume', 'მოცულ', 'объем', 'объём', 'weight', 'წონ', 'вес', 'option', 'ვარიანტ', 'вариант'],
        // …and its second: color, shade, material, flavor.
        'color' => ['color', 'colour', 'ფერი', 'цвет', 'shade', 'ელფერ', 'оттенок', 'material', 'მასალ', 'материал', 'flavor', 'flavour', 'გემო', 'вкус'],
        'stock' => ['stock', 'qty', 'quantity', 'inventory', 'მარაგ', 'რაოდენ', 'ნაშთ', 'количеств', 'остаток', 'наличие'],
        'sell_price' => ['price', 'sell', 'sale', 'ფასი', 'გასაყიდ', 'цена', 'стоимость'],
        'name' => ['name', 'product', 'title', 'item', 'დასახელ', 'სახელ', 'პროდუქ', 'ნივთ', 'название', 'наименование', 'товар'],
    ];

    /**
     * @param  list<string>  $headers
     * @param  array{0?: string, 1?: string}  $optionNames  What the shop calls a product's two options (its own words count too).
     * @return array<string, int|null>
     */
    public function guess(array $headers, array $optionNames = []): array
    {
        $mapping = array_fill_keys(array_keys(self::KEYWORDS), null);
        $taken = [];
        $keywordsByField = self::KEYWORDS;

        foreach (['size' => $optionNames[0] ?? null, 'color' => $optionNames[1] ?? null] as $field => $name) {
            if (is_string($name) && trim($name) !== '') {
                array_unshift($keywordsByField[$field], mb_strtolower(trim($name)));
            }
        }

        foreach ($keywordsByField as $field => $keywords) {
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
