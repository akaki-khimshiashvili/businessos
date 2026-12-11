<?php

namespace App\Services\Catalog;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Messages\JSONOutputFormat;
use Anthropic\Messages\OutputConfig;
use App\Models\Product;
use App\Models\Shop;
use App\Services\Health\Alerter;
use App\Support\ShopMarket;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * English names for the shop's products and categories, for the website's English version and buyers who write in
 * English. Claude translates them the way a shop would name them in English (a product name, not a word-for-word
 * gloss); brand and model names stay as they are. Without an Anthropic key nothing is translated.
 */
class CatalogTranslator
{
    /** Names sent to Claude at once. */
    private const BATCH = 60;

    /** Names sent at once for Georgian: two names back for each, and Georgian takes many tokens. */
    private const GEORGIAN_BATCH = 30;

    public function __construct(private ProductCategories $categories) {}

    public function available(): bool
    {
        return (string) config('services.anthropic.api_key') !== '';
    }

    /**
     * English for each text (texts already in English come back as they are). Missing from the result: not translated.
     *
     * @param  list<string>  $texts
     * @return array<string, string> text => English
     */
    public function translate(array $texts, ?Shop $shop = null): array
    {
        $texts = array_values(array_unique(array_filter(array_map(trim(...), $texts), fn (string $text): bool => $text !== '')));

        if ($texts === [] || ! $this->available()) {
            return [];
        }

        $translated = [];

        foreach (array_chunk($texts, self::BATCH) as $batch) {
            try {
                foreach ($this->askClaude($batch, $this->englishPrompt($shop), ['english']) as $source => $item) {
                    $translated[$source] = $item['english'];
                }
            } catch (AnthropicException $exception) {
                app(Alerter::class)->raise('ai.translate', 'warning', 'Claude could not translate product names',
                    $exception->getMessage()."\nNames stay without English until the next try.", [], $shop?->id);

                break;
            }
        }

        return $translated;
    }

    /**
     * Georgian, and English, for names written without Georgian letters: an English catalog (a Shopify store, a
     * spreadsheet in English) or Georgian typed in Latin letters ("kaba"). Brand and model names stay as written.
     * Missing from the result: not translated.
     *
     * @param  list<string>  $texts
     * @return array<string, array{georgian: string, english: string}> text => names
     */
    public function toGeorgian(array $texts, ?Shop $shop = null): array
    {
        $texts = array_values(array_unique(array_filter(array_map(trim(...), $texts), fn (string $text): bool => $text !== '')));

        if ($texts === [] || ! $this->available()) {
            return [];
        }

        $translated = [];

        foreach (array_chunk($texts, self::GEORGIAN_BATCH) as $batch) {
            try {
                $translated += $this->askClaude($batch, $this->georgianPrompt($shop), ['georgian', 'english']);
            } catch (AnthropicException $exception) {
                app(Alerter::class)->raise('ai.translate', 'warning', 'Claude could not translate product names',
                    $exception->getMessage()."\nNames stay as they are until the next try.", [], $shop?->id);

                break;
            }
        }

        return $translated;
    }

    /**
     * Whether a name needs a Georgian version: it has letters, none of them Georgian.
     */
    public static function needsGeorgian(string $name): bool
    {
        return preg_match('/\p{Georgian}/u', $name) !== 1 && preg_match('/\p{L}/u', $name) === 1;
    }

    /**
     * Gives every product and category of the shop without an English name one. Returns how many were filled.
     *
     * @return array{products: int, categories: int}
     */
    public function fillMissing(Shop $shop): array
    {
        $filled = ['products' => 0, 'categories' => 0];
        $this->fillGeorgian($shop, $filled);

        Product::query()->where(fn ($query) => $query->whereNull('name_en')->orWhere('name_en', ''))
            ->select(['id', 'name', 'name_en'])
            ->chunkById(self::BATCH * 3, function (Collection $products) use ($shop, &$filled): void {
                $english = $this->translate($products->pluck('name')->all(), $shop);

                foreach ($products as $product) {
                    if (isset($english[trim($product->name)])) {
                        $product->forceFill(['name_en' => mb_substr($english[trim($product->name)], 0, 160)])->saveQuietly();
                        $filled['products']++;
                    }
                }
            });

        $names = Product::query()->whereNotNull('category')->where('category', '!=', '')->distinct()->pluck('category')->all();
        $missing = array_keys(array_filter($this->categories->englishNames($shop, $names), fn (?string $english): bool => $english === null));
        $english = $this->translate($missing, $shop);
        $this->categories->saveEnglishNames($shop, array_intersect_key($english, array_flip($missing)));
        $filled['categories'] = count(array_intersect_key($english, array_flip($missing)));

        return $filled;
    }

    /**
     * Products and categories named without Georgian letters get a Georgian name; the English one is kept as their
     * English name (for a product from Shopify, its Shopify title exactly, so a re-import knows it is the same).
     *
     * @param  array{products: int, categories: int}  $filled
     */
    private function fillGeorgian(Shop $shop, array &$filled): void
    {
        Product::query()->where(fn ($query) => $query->whereNull('name_en')->orWhere('name_en', ''))
            ->select(['id', 'name', 'name_en', 'shopify_id'])
            ->chunkById(self::BATCH * 3, function (Collection $products) use ($shop, &$filled): void {
                $foreign = $products->filter(fn (Product $product): bool => self::needsGeorgian($product->name));
                $names = $this->toGeorgian($foreign->pluck('name')->all(), $shop);

                foreach ($foreign as $product) {
                    $original = trim($product->name);

                    if (! isset($names[$original])) {
                        continue;
                    }

                    $georgian = mb_substr($names[$original]['georgian'], 0, 160);

                    $product->forceFill([
                        'name' => $georgian,
                        'name_en' => mb_substr($product->shopify_id !== null ? $original : $names[$original]['english'], 0, 160),
                        'name_translated_at' => $georgian !== $original ? now() : null,
                    ])->saveQuietly();
                    $filled['products']++;
                }
            });

        $foreign = array_values(array_filter(
            Product::query()->whereNotNull('category')->where('category', '!=', '')->distinct()->pluck('category')->all(),
            fn (string $name): bool => self::needsGeorgian($name),
        ));

        foreach ($this->toGeorgian($foreign, $shop) as $original => $names) {
            $georgian = mb_substr($names['georgian'], 0, 60);

            if ($georgian !== $original) {
                $this->categories->rename($shop, $original, $georgian);
            }

            $this->categories->saveEnglishNames($shop, [$georgian => $names['english']]);
            $filled['categories']++;
        }
    }

    private function englishPrompt(?Shop $shop): string
    {
        $kind = $shop !== null ? $shop->type()->value : 'general';
        $country = $shop !== null ? ShopMarket::country($shop) : 'Georgia';

        return <<<PROMPT
            You translate the product and category names of a small online shop in {$country} ({$kind} shop) into English, for the English version of its website and for buyers who write in English.
            The names are in the shop's own language (mostly Georgian, sometimes Georgian typed in Latin letters: "kaba", "chanta"), in other languages, or already English.
            - Write each as an English shop would name it: short, natural, Title Case only for brand or model names, otherwise sentence case ("Black linen dress", "Leather crossbody bag").
            - Keep brand names, model names, codes, sizes and numbers exactly as written ("Nike Air Max 90", "iPhone 15 case", "XL").
            - A name already in English comes back unchanged.
            - Never add words that are not in the name (no "beautiful", no "new").
            Answer with one item per name, "source" copied exactly as given.
            PROMPT;
    }

    private function georgianPrompt(?Shop $shop): string
    {
        $kind = $shop !== null ? $shop->type()->value : 'general';

        return <<<PROMPT
            You name the products and categories of a small online shop in Georgia ({$kind} shop) in Georgian, for its Georgian website and buyers. The names you get have no Georgian letters: mostly English, sometimes Georgian typed in Latin letters ("kaba", "chanta"), sometimes Russian.
            For each name give:
            - "georgian": the name as a Georgian shop would write it, in Georgian script, short and natural. Translate every descriptive word (what the item is, its color, material, style); keep in Latin letters only real brand names, model names, codes, sizes and numbers. Drop "The" at the start.
              Examples: "Black linen dress" → "შავი სელის კაბა"; "The Minimal Snowboard" → "მინიმალისტური სნოუბორდი"; "Ski Wax" → "თხილამურის ცვილი"; "The Collection Snowboard: Oxygen" → "კოლექციის სნოუბორდი: Oxygen"; "Nike Air Max 90 sneakers" → "Nike Air Max 90 კეტები"; "iPhone 15 case" → "iPhone 15-ის ქეისი"; "Nike Air Max 90" → "Nike Air Max 90" (only a brand and model).
            - "english": the name in English as a shop would write it. A name already in English is copied exactly as given.
            Never add words that are not in the name (no "ლამაზი", no "ახალი"), and never leave a word out (only a leading "The").
            Answer with one item per name, "source" copied exactly as given.
            PROMPT;
    }

    /**
     * Asks Claude for the given fields of each text.
     *
     * @param  list<string>  $texts
     * @param  list<string>  $fields
     * @return array<string, array<string, string>> source => field => value (only items with every field filled)
     *
     * @throws AnthropicException
     */
    private function askClaude(array $texts, string $system, array $fields): array
    {
        $schema = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['items'],
            'properties' => [
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['source', ...$fields],
                        'properties' => ['source' => ['type' => 'string'], ...array_fill_keys($fields, ['type' => 'string'])],
                    ],
                ],
            ],
        ];

        $response = app(Client::class)->messages->create(
            maxTokens: 4096,
            messages: [['role' => 'user', 'content' => json_encode($texts, JSON_UNESCAPED_UNICODE)]],
            model: (string) config('businessos.assistant.model'),
            system: $system,
            outputConfig: OutputConfig::with(effort: 'low', format: JSONOutputFormat::with(schema: $schema)),
        );

        Log::debug('Catalog translator call', ['fields' => $fields, 'names' => count($texts), 'input' => $response->usage->inputTokens, 'output' => $response->usage->outputTokens]);

        $json = '';

        foreach ($response->content as $block) {
            if ($block->type === 'text') {
                $json .= $block->text;
            }
        }

        $read = json_decode($json, true);
        $wanted = array_flip($texts);
        $translated = [];

        foreach (is_array($read['items'] ?? null) ? $read['items'] : [] as $item) {
            $source = is_string($item['source'] ?? null) ? trim($item['source']) : '';
            $values = [];

            foreach ($fields as $field) {
                $values[$field] = is_string($item[$field] ?? null) ? trim(preg_replace('/\s+/u', ' ', $item[$field]) ?? '') : '';
            }

            if (isset($wanted[$source]) && ! in_array('', $values, true)) {
                $translated[$source] = $values;
            }
        }

        return $translated;
    }
}
