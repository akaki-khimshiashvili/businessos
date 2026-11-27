<?php

namespace App\Services\Catalog;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Messages\JSONOutputFormat;
use Anthropic\Messages\OutputConfig;
use App\Enums\PromotionType;
use App\Models\Product;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Turns the owner's own words about a sale ("1+1 on all dresses until Sunday", "−20% on jeans this weekend") into a
 * filled-in sale form. Nothing is saved: the owner checks the form and saves it.
 *
 * With an Anthropic key, Claude reads it (any language, any wording); without one, simple patterns do (1+1, 20%,
 * "3 for 100", free delivery).
 */
class PromotionDrafter
{
    /** Catalogs up to this size go to Claude whole, so it can pick the products by meaning ("all dresses"). */
    private const MAX_PRODUCTS = 300;

    /**
     * @return array{draft: array<string, mixed>, understood: bool, summary: string|null, unmatched: list<string>, byAi: bool}
     *                                                                                                                         draft: the sale form's fields (money as typed, e.g. "12.50"); understood: false when the words do not describe a sale
     */
    public function draft(string $text): array
    {
        $products = Product::query()->where('is_active', true)->orderBy('name')->limit(self::MAX_PRODUCTS)->get(['id', 'name', 'sell_price']);

        if ((string) config('services.anthropic.api_key') !== '') {
            try {
                $read = $this->askClaude($text, $products);

                if ($read !== null) {
                    return $this->toDraft($read, $products, byAi: true);
                }
            } catch (AnthropicException $exception) {
                Log::warning('Sale drafter: Claude did not answer', ['error' => $exception->getMessage()]);
            }
        }

        return $this->toDraft($this->readPatterns($text, $products), $products, byAi: false);
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return array<string, mixed>|null
     *
     * @throws AnthropicException
     */
    private function askClaude(string $text, Collection $products): ?array
    {
        $catalog = $products->map(fn (Product $product): string => '- '.$product->name.': '.Money::format($product->sell_price, 'en'))->implode("\n");
        $today = CarbonImmutable::now()->format('l, j F Y');
        $types = implode(', ', PromotionType::values());

        $system = <<<PROMPT
            A shop owner in Georgia describes a sale they are running, in their own words (Georgian, English or Russian). Turn it into the sale's settings as JSON. Today is {$today}; dates are YYYY-MM-DD.

            Kinds ("type", one of {$types}):
            - percent: a percent off each item ("percent"). "-20%", "20%-იანი ფასდაკლება".
            - amount_off: an amount off each item ("amount_lari").
            - fixed_price: each item costs a set price ("price_lari"). "everything 50 ₾".
            - buy_get: buy "buy" items, get "get" more at "get_percent" percent off (100 = free). "1+1" is buy 1 get 1 at 100; "2+1" is buy 2 get 1 at 100; "1+2" is buy 1 get 2 at 100; "second one half price" is buy 1 get 1 at 50.
            - bundle: "quantity" items together for "price_lari". "3 for 100 ₾", "3 ცალი 100 ლარად".
            - order_discount: an order of at least "min_total_lari" gets "percent" off or "amount_lari" off.
            - free_delivery: free courier delivery, from "min_total_lari" if they say so.
            - gift: "gift_product" free with the order (from "min_total_lari" if they say so).

            Products: "all_products" true when the sale is on everything; otherwise list in "products" the catalog products it is on, by their names exactly as in the catalog. Match by meaning ("all dresses" = every product that is a dress; "джинсы" = jeans). Put words that name products you cannot find in the catalog in "unmatched".
            Dates: "starts_on" and "ends_on" only when they say when (e.g. "until Sunday" is the coming Sunday, "this weekend" is the coming Saturday to Sunday, "today only" is today); otherwise null.
            "name": the sale's name if they give one, otherwise a short name in the language they wrote in (e.g. "1+1 კაბებზე").
            "note": conditions buyers should hear that do not fit the fields ("only for online orders"), else null.
            "summary": one short sentence in the language they wrote in, saying what the sale does, on what and until when, so they can check it.
            "understood": false when the text does not describe a sale; then the rest may be null.
            Never invent numbers they did not give: use null.

            Catalog:
            {$catalog}
            PROMPT;

        $nullable = fn (string $type): array => ['anyOf' => [['type' => $type], ['type' => 'null']]];
        $schema = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['understood', 'name', 'type', 'percent', 'amount_lari', 'price_lari', 'buy', 'get', 'get_percent', 'quantity', 'min_total_lari', 'gift_product', 'all_products', 'products', 'unmatched', 'starts_on', 'ends_on', 'note', 'summary'],
            'properties' => [
                'understood' => ['type' => 'boolean'],
                'name' => $nullable('string'),
                'type' => ['anyOf' => [['type' => 'string', 'enum' => PromotionType::values()], ['type' => 'null']]],
                'percent' => $nullable('integer'),
                'amount_lari' => $nullable('number'),
                'price_lari' => $nullable('number'),
                'buy' => $nullable('integer'),
                'get' => $nullable('integer'),
                'get_percent' => $nullable('integer'),
                'quantity' => $nullable('integer'),
                'min_total_lari' => $nullable('number'),
                'gift_product' => $nullable('string'),
                'all_products' => ['type' => 'boolean'],
                'products' => ['type' => 'array', 'items' => ['type' => 'string']],
                'unmatched' => ['type' => 'array', 'items' => ['type' => 'string']],
                'starts_on' => $nullable('string'),
                'ends_on' => $nullable('string'),
                'note' => $nullable('string'),
                'summary' => $nullable('string'),
            ],
        ];

        $response = app(Client::class)->messages->create(
            maxTokens: 1024,
            messages: [['role' => 'user', 'content' => mb_substr($text, 0, 1000)]],
            model: (string) config('businessos.assistant.model'),
            system: $system,
            outputConfig: OutputConfig::with(effort: 'low', format: JSONOutputFormat::with(schema: $schema)),
        );

        if ($response->stopReason === 'refusal') {
            return null;
        }

        $json = '';

        foreach ($response->content as $block) {
            if ($block->type === 'text') {
                $json .= $block->text;
            }
        }

        $read = json_decode($json, true);

        return is_array($read) ? $read : null;
    }

    /**
     * The common shapes, without AI: "1+1", "20%", "3 for 100", free delivery, and product names from the catalog.
     *
     * @param  Collection<int, Product>  $products
     * @return array<string, mixed>
     */
    private function readPatterns(string $text, Collection $products): array
    {
        $lower = mb_strtolower($text);
        $read = ['understood' => true, 'all_products' => (bool) preg_match('/ყველა|ყველაფერ|all |everything|всё|все /u', $lower.' ')];

        if (preg_match('/(\d+)\s*\+\s*(\d+)/u', $lower, $match) === 1) {
            $read += ['type' => 'buy_get', 'buy' => (int) $match[1], 'get' => (int) $match[2], 'get_percent' => 100];
        } elseif (preg_match('/(\d+)\s*(?:ცალი|ც\.?|items?|for|за|шт\.?)\s*(?:for|за)?\s*(\d+(?:[.,]\d+)?)\s*(?:₾|ლარ|gel|лар)/u', $lower, $match) === 1) {
            $read += ['type' => 'bundle', 'quantity' => (int) $match[1], 'price_lari' => (float) str_replace(',', '.', $match[2])];
        } elseif (preg_match('/უფასო\s*(?:მიწოდება|მიტანა)|free\s*(?:delivery|shipping)|бесплатн\w*\s*доставк/u', $lower) === 1) {
            preg_match('/(\d+(?:[.,]\d+)?)\s*(?:₾|ლარ|gel|лар)/u', $lower, $minimum);
            $read += ['type' => 'free_delivery', 'min_total_lari' => isset($minimum[1]) ? (float) str_replace(',', '.', $minimum[1]) : null, 'all_products' => true];
        } elseif (preg_match('/(\d{1,2})\s*%/u', $lower, $match) === 1) {
            $read += ['type' => 'percent', 'percent' => (int) $match[1]];
        } else {
            $read['understood'] = false;
        }

        $stems = collect(preg_split('/[^\p{L}\p{N}]+/u', $lower) ?: [])->filter(fn (string $word): bool => mb_strlen($word) >= 4)->map(fn (string $word): string => mb_substr($word, 0, 4));
        $read['products'] = $products->filter(fn (Product $product): bool => $stems->contains(fn (string $stem): bool => str_contains(mb_strtolower($product->name), $stem)))->pluck('name')->all();

        return $read;
    }

    /**
     * What was read, as the sale form's fields. Products are matched to the catalog by exact name, else a unique partial match.
     *
     * @param  array<string, mixed>  $read
     * @param  Collection<int, Product>  $products
     * @return array{draft: array<string, mixed>, understood: bool, summary: string|null, unmatched: list<string>, byAi: bool}
     */
    private function toDraft(array $read, Collection $products, bool $byAi): array
    {
        $type = PromotionType::tryFrom((string) ($read['type'] ?? '')) ?? PromotionType::Percent;
        $int = fn (string $key): string => is_numeric($read[$key] ?? null) ? (string) (int) $read[$key] : '';
        $money = fn (string $key): string => is_numeric($read[$key] ?? null) ? Money::toInput((int) round(((float) $read[$key]) * 100)) : '';
        $unmatched = array_values(array_filter(array_map('strval', (array) ($read['unmatched'] ?? []))));
        $ids = [];

        foreach ((array) ($read['products'] ?? []) as $name) {
            $product = $this->productNamed((string) $name, $products);

            $product !== null ? $ids[] = $product->id : $unmatched[] = (string) $name;
        }

        $gift = isset($read['gift_product']) ? $this->productNamed((string) $read['gift_product'], $products) : null;
        $date = fn (string $key): string => is_string($read[$key] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $read[$key]) === 1 ? $read[$key] : '';
        $allProducts = (bool) ($read['all_products'] ?? false) || ($ids === [] && in_array($type, [PromotionType::OrderDiscount, PromotionType::FreeDelivery], true));

        return [
            'draft' => [
                'name' => mb_substr(trim((string) ($read['name'] ?? '')) ?: $this->defaultName($type, $read), 0, 120),
                'type' => $type->value,
                'percent' => $int('percent'),
                'amount' => $money('amount_lari'),
                'price' => $money('price_lari'),
                'buy' => $int('buy') ?: '1',
                'get' => $int('get') ?: '1',
                'get_percent' => $int('get_percent') ?: '100',
                'quantity' => $int('quantity') ?: '2',
                'min_total' => $money('min_total_lari'),
                'gift_product_id' => $gift?->id,
                'all_products' => $allProducts,
                'product_ids' => $allProducts ? [] : array_values(array_unique($ids)),
                'starts_on' => $date('starts_on'),
                'ends_on' => $date('ends_on'),
                'is_active' => true,
                'note' => trim((string) ($read['note'] ?? '')),
            ],
            'understood' => (bool) ($read['understood'] ?? false),
            'summary' => is_string($read['summary'] ?? null) && trim($read['summary']) !== '' ? trim($read['summary']) : null,
            'unmatched' => array_values(array_unique($unmatched)),
            'byAi' => $byAi,
        ];
    }

    /**
     * @param  Collection<int, Product>  $products
     */
    private function productNamed(string $name, Collection $products): ?Product
    {
        $name = mb_strtolower(trim($name));

        if ($name === '') {
            return null;
        }

        $exact = $products->first(fn (Product $product): bool => mb_strtolower($product->name) === $name);

        if ($exact !== null) {
            return $exact;
        }

        $partial = $products->filter(fn (Product $product): bool => str_contains(mb_strtolower($product->name), $name) || str_contains($name, mb_strtolower($product->name)));

        return $partial->count() === 1 ? $partial->first() : null;
    }

    /**
     * @param  array<string, mixed>  $read
     */
    private function defaultName(PromotionType $type, array $read): string
    {
        return match ($type) {
            PromotionType::BuyGet => ($read['buy'] ?? 1).'+'.($read['get'] ?? 1),
            PromotionType::Percent => '-'.($read['percent'] ?? '').'%',
            default => __($type->label()),
        };
    }
}
