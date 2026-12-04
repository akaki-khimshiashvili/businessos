<?php

namespace App\Services\Catalog;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Messages\JSONOutputFormat;
use Anthropic\Messages\OutputConfig;
use App\Models\Product;
use App\Models\Shop;
use App\Services\Health\Alerter;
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
                $translated += $this->askClaude($batch, $shop);
            } catch (AnthropicException $exception) {
                app(Alerter::class)->raise('ai.translate', 'warning', 'Claude could not translate product names',
                    $exception->getMessage()."\nNames stay without English until the next try.", [], $shop?->id);

                break;
            }
        }

        return $translated;
    }

    /**
     * Gives every product and category of the shop without an English name one. Returns how many were filled.
     *
     * @return array{products: int, categories: int}
     */
    public function fillMissing(Shop $shop): array
    {
        $filled = ['products' => 0, 'categories' => 0];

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
     * @param  list<string>  $texts
     * @return array<string, string>
     *
     * @throws AnthropicException
     */
    private function askClaude(array $texts, ?Shop $shop): array
    {
        $kind = $shop !== null ? $shop->type()->value : 'general';
        $system = <<<PROMPT
            You translate the product and category names of a small online shop in Georgia ({$kind} shop) into English, for the English version of its website and for buyers who write in English.
            The names are mostly Georgian, sometimes Georgian typed in Latin letters ("kaba", "chanta"), Russian, or already English.
            - Write each as an English shop would name it: short, natural, Title Case only for brand or model names, otherwise sentence case ("Black linen dress", "Leather crossbody bag").
            - Keep brand names, model names, codes, sizes and numbers exactly as written ("Nike Air Max 90", "iPhone 15 case", "XL").
            - A name already in English comes back unchanged.
            - Never add words that are not in the name (no "beautiful", no "new").
            Answer with one item per name, "source" copied exactly as given.
            PROMPT;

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
                        'required' => ['source', 'english'],
                        'properties' => [
                            'source' => ['type' => 'string'],
                            'english' => ['type' => 'string'],
                        ],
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

        Log::debug('Catalog translator call', ['names' => count($texts), 'input' => $response->usage->inputTokens, 'output' => $response->usage->outputTokens]);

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
            $english = is_string($item['english'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $item['english']) ?? '') : '';

            if (isset($wanted[$source]) && $english !== '') {
                $translated[$source] = $english;
            }
        }

        return $translated;
    }
}
