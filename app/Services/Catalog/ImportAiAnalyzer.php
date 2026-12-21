<?php

namespace App\Services\Catalog;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Messages\JSONOutputFormat;
use Anthropic\Messages\OutputConfig;
use App\Models\ProductImport;
use App\Models\Shop;
use App\Services\Health\Alerter;
use App\Support\ShopMarket;
use Illuminate\Support\Facades\Log;

/**
 * Lets Claude read an uploaded product file the way a person would: which column is the name, the price, the category,
 * what the shop's sizes and colors are called, and what looks odd. It also sorts new products into categories after the
 * import. Without an Anthropic key, or when Claude fails, nothing here is used and the plain column guesser decides.
 */
class ImportAiAnalyzer
{
    /** Names sent to Claude at once when sorting products into categories. */
    private const CATEGORY_BATCH = 60;

    /** Cells longer than this are cut before they are sent. */
    private const CELL_LIMIT = 120;

    public function available(): bool
    {
        return (string) config('services.anthropic.api_key') !== '';
    }

    /**
     * The column for each product field and what the owner should check, or null when Claude could not read the file.
     *
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows  The first rows of the file.
     * @return array{mapping: array<string, int|null>, notes: list<string>}|null
     */
    public function analyze(Shop $shop, string $fileName, array $headers, array $rows): ?array
    {
        if (! $this->available() || $headers === []) {
            return null;
        }

        $fields = ProductImport::FIELDS;
        $nullableColumn = ['type' => ['integer', 'null']];
        $schema = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['mapping', 'notes'],
            'properties' => [
                'mapping' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => $fields,
                    'properties' => array_fill_keys($fields, $nullableColumn),
                ],
                'notes' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ];

        $table = [
            'file' => $fileName,
            'columns' => array_map(fn (string $header, int $index): array => ['column' => $index, 'header' => $this->cell($header)], $headers, array_keys($headers)),
            'first_rows' => array_map(fn (array $row): array => array_map($this->cell(...), array_slice($row, 0, count($headers))), array_slice($rows, 0, 20)),
        ];

        try {
            $read = $this->ask($this->analysisPrompt($shop), json_encode($table, JSON_UNESCAPED_UNICODE), $schema, 2048);
        } catch (AnthropicException $exception) {
            $this->alert($shop, 'Claude could not read an uploaded product file', $exception);

            return null;
        }

        return $this->checked($read, count($headers));
    }

    /**
     * A category for each product name, reusing the shop's own categories where one fits. Names missing from the result got none.
     *
     * @param  list<string>  $names
     * @param  list<string>  $known  Categories the shop already uses or is offered.
     * @return array<string, string> name => category
     */
    public function categorize(Shop $shop, array $names, array $known): array
    {
        $names = array_values(array_unique(array_filter(array_map(trim(...), $names), fn (string $name): bool => $name !== '')));

        if ($names === [] || ! $this->available()) {
            return [];
        }

        $schema = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['items'],
            'properties' => ['items' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['source', 'category'],
                    'properties' => ['source' => ['type' => 'string'], 'category' => ['type' => 'string']],
                ],
            ]],
        ];
        $sorted = [];

        foreach (array_chunk($names, self::CATEGORY_BATCH) as $batch) {
            try {
                $read = $this->ask($this->categoryPrompt($shop, $known), json_encode($batch, JSON_UNESCAPED_UNICODE), $schema, 4096);
            } catch (AnthropicException $exception) {
                $this->alert($shop, 'Claude could not sort imported products into categories', $exception);

                break;
            }

            $wanted = array_flip($batch);

            foreach (is_array($read['items'] ?? null) ? $read['items'] : [] as $item) {
                $source = is_string($item['source'] ?? null) ? trim($item['source']) : '';
                $category = is_string($item['category'] ?? null) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $item['category'])), 0, 60) : '';

                if (isset($wanted[$source]) && $category !== '') {
                    $sorted[$source] = $category;
                    // What it just invented is offered to the next batch, so the same kind of product gets the same name.
                    $known[] = $category;
                }
            }

            $known = array_values(array_unique($known));
        }

        return $sorted;
    }

    /**
     * One clean name for each category written in a file: "shirts", "Shirts " and "პერანგები" become one, in the shop's language.
     * A category missing from the result is left as it was written.
     *
     * @param  list<string>  $names  Distinct categories as the file wrote them.
     * @param  list<string>  $known  Categories the shop already has.
     * @return array<string, string> written => clean
     */
    public function tidyCategories(Shop $shop, array $names, array $known): array
    {
        $names = array_values(array_unique(array_filter(array_map(trim(...), $names), fn (string $name): bool => $name !== '')));

        if (count($names) < 2 || ! $this->available()) {
            return [];
        }

        $schema = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['items'],
            'properties' => ['items' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['source', 'category'],
                    'properties' => ['source' => ['type' => 'string'], 'category' => ['type' => 'string']],
                ],
            ]],
        ];
        $language = $shop->buyerLanguage() === 'ka' ? 'Georgian' : 'English';
        $list = $known === [] ? '(none yet)' : implode('; ', array_slice($known, 0, 60));
        $system = <<<PROMPT
            You tidy the category names of a small online shop's product file. The same category is often written several ways: different capital letters, a trailing space, singular or plural, another language ("shirts", "Shirts ", "პერანგები", "рубашки").
            Give every name a clean category in {$language}: a short plural group name of one to three words. Names that mean the same thing get exactly the same clean name. Reuse one of the shop's existing categories, written exactly as given, whenever it means the same: {$list}
            Answer one item per name, "source" copied exactly as given.
            PROMPT;

        try {
            $read = $this->ask($system, json_encode($names, JSON_UNESCAPED_UNICODE), $schema, 4096);
        } catch (AnthropicException $exception) {
            $this->alert($shop, 'Claude could not tidy the categories of an imported file', $exception);

            return [];
        }

        $wanted = array_flip($names);
        $clean = [];

        foreach (is_array($read['items'] ?? null) ? $read['items'] : [] as $item) {
            $source = is_string($item['source'] ?? null) ? trim($item['source']) : '';
            $category = is_string($item['category'] ?? null) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $item['category'])), 0, 60) : '';

            if (isset($wanted[$source]) && $category !== '') {
                $clean[$source] = $category;
            }
        }

        return $clean;
    }

    /**
     * Keeps only what can be trusted: real columns, each used once, and a column for the name.
     *
     * @param  array<string, mixed>  $read
     * @return array{mapping: array<string, int|null>, notes: list<string>}|null
     */
    private function checked(array $read, int $columns): ?array
    {
        $mapping = [];
        $used = [];

        foreach (ProductImport::FIELDS as $field) {
            $column = $read['mapping'][$field] ?? null;
            $valid = is_int($column) && $column >= 0 && $column < $columns && ! isset($used[$column]);

            $mapping[$field] = $valid ? $column : null;

            if ($valid) {
                $used[$column] = true;
            }
        }

        if ($mapping['name'] === null) {
            return null;
        }

        $notes = array_values(array_filter(
            array_map(fn (mixed $note): string => is_string($note) ? mb_substr(trim($note), 0, 240) : '', (array) ($read['notes'] ?? [])),
            fn (string $note): bool => $note !== '',
        ));

        return ['mapping' => $mapping, 'notes' => array_slice($notes, 0, 4)];
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     *
     * @throws AnthropicException
     */
    private function ask(string $system, string $content, array $schema, int $maxTokens): array
    {
        $response = app(Client::class)->messages->create(
            maxTokens: $maxTokens,
            messages: [['role' => 'user', 'content' => $content]],
            model: (string) config('businessos.assistant.model'),
            system: $system,
            outputConfig: OutputConfig::with(effort: 'low', format: JSONOutputFormat::with(schema: $schema)),
        );

        Log::debug('Import AI call', ['input' => $response->usage->inputTokens, 'output' => $response->usage->outputTokens]);

        $json = '';

        foreach ($response->content as $block) {
            if ($block->type === 'text') {
                $json .= $block->text;
            }
        }

        $read = json_decode($json, true);

        return is_array($read) ? $read : [];
    }

    private function cell(string $value): string
    {
        return mb_substr(trim($value), 0, self::CELL_LIMIT);
    }

    private function alert(Shop $shop, string $title, AnthropicException $exception): void
    {
        app(Alerter::class)->raise('ai.import', 'warning', $title, $exception->getMessage()."\nThe file is matched by column names instead.", [], $shop->id);
    }

    private function analysisPrompt(Shop $shop): string
    {
        $country = ShopMarket::country($shop);
        $language = $shop->buyerLanguage() === 'ka' ? 'Georgian' : 'English';
        [$first, $second] = $shop->optionLabels('en');
        $kinds = implode(', ', array_map(fn ($kind): string => $kind->value, $shop->kinds()));

        return <<<PROMPT
            You read a product spreadsheet uploaded by a small online shop in {$country} (it sells: {$kinds}) and say which column holds which product field. The columns are numbered from 0; you get each column's header and the first rows of the file. Headers may be in Georgian, English or Russian, or missing or meaningless: then judge from the values.
            Fields (answer the column number, or null when the file has no such column):
            - name: what the product is called. If one column mixes the name with size or color ("Dress black M"), still pick it.
            - group: only when product names are written on the first row of a product and left blank on its other rows (Shopify exports, merged cells): the column that has the same value on every row of one product, such as a handle or product id. Otherwise null.
            - sku: a code, article or barcode.
            - category: a product group, department or type ("Dresses", "Shoes").
            - description: free text about the product (material, care, details); not the name.
            - size: this shop calls its first option "{$first}": size, volume, weight, model number.
            - color: this shop calls its second option "{$second}": color, shade, material, flavor.
            - stock: how many are in stock.
            - sell_price: the price buyers pay. Not the wholesale or purchase price, not a total, not a discount.
            - cost_price: what the shop paid; the wholesale or purchase price.
            Use each column for at most one field. Leave a field null rather than guess wildly.
            "notes": up to 3 short sentences for the owner, written in {$language} using that language's own script (Georgian in Georgian letters, never in Latin letters). Only things you are sure about and the owner should check: names that carry size or color inside them, prices in mixed currencies or words, rows that are headings, totals or comments, values in the stock column that are not numbers. Never describe the mapping, never guess about a column, say nothing when the file is clear.
            PROMPT;
    }

    /**
     * @param  list<string>  $known
     */
    private function categoryPrompt(Shop $shop, array $known): string
    {
        $language = $shop->buyerLanguage() === 'ka' ? 'Georgian' : 'English';
        $list = $known === [] ? '(none yet)' : implode('; ', array_slice($known, 0, 60));

        return <<<PROMPT
            You sort the products of a small online shop into categories for its website. You get product names (Georgian, English, Russian or mixed). For each, answer a category in {$language}.
            - Reuse one of these existing categories, written exactly as given, whenever it fits: {$list}
            - Otherwise make a short plural group name of one to three words that a shop would use ("Dresses", "Sneakers", "Face care"), and use that same name for every product of that kind.
            - Never answer "Other", "Miscellaneous" or a brand name. Make about as many categories as a shop would shelve, not one per product.
            Answer one item per name, "source" copied exactly as given.
            PROMPT;
    }
}
