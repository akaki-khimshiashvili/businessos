<?php

namespace App\Services\Catalog;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Messages\JSONOutputFormat;
use Anthropic\Messages\OutputConfig;
use App\Enums\Currency;
use App\Enums\PromotionType;
use App\Models\Product;
use App\Services\Health\Alerter;
use App\Support\Money;
use App\Support\ShopMarket;
use App\Support\Tenancy\CurrentShop;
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
    private const MAX_PRODUCTS = 350;

    /**
     * @return array{draft: array<string, mixed>, understood: bool, summary: string|null, unmatched: list<string>, byAi: bool}
     *                                                                                                                         draft: the sale form's fields (money as typed, e.g. "12.50"); understood: false when the words do not describe a sale
     */
    public function draft(string $text): array
    {
        // The newest ones when a shop has more (after a move to a smaller plan), listed by name.
        $products = Product::query()->where('is_active', true)->latest('id')->limit(self::MAX_PRODUCTS)->get(['id', 'name', 'sell_price'])->sortBy('name')->values();

        if ((string) config('services.anthropic.api_key') !== '') {
            try {
                $read = $this->askClaude($text, $products);

                if ($read !== null) {
                    return $this->toDraft($read, $products, byAi: true);
                }
            } catch (AnthropicException $exception) {
                // The owner still gets the simpler reading below, but someone should know the AI one is failing.
                app(Alerter::class)->raise('ai.sale_drafter', 'warning', 'Claude could not fill in a sale from the owner’s words',
                    $exception->getMessage()."\nOwners get the simpler pattern reading meanwhile.", [], app(CurrentShop::class)->id());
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
        $shop = app(CurrentShop::class)->get();
        $currency = $shop?->currency() ?? Currency::Gel;
        $country = $shop !== null ? ShopMarket::country($shop) : 'Georgia';
        $typedAs = $shop === null || $shop->isGeorgian() ? ' (Georgian, also typed in Latin letters like "aqcia", "nivti", "kompleqti", "lari"; English or Russian)' : ' (in English or the local language)';
        $catalog = $products->map(fn (Product $product): string => '- '.$product->name.': '.Money::format($product->sell_price, 'en', $currency))->implode("\n");
        $today = CarbonImmutable::now()->format('l, j F Y');
        $types = implode(', ', PromotionType::values());

        $system = <<<PROMPT
            A shop owner in {$country} describes a sale they are running, in their own words{$typedAs}. Every amount is in {$currency->label()} ({$currency->value}), the shop's currency: the "…_lari" fields hold whole units of it (the name is historical). Turn it into the sale's settings as JSON. Today is {$today}; dates are YYYY-MM-DD.

            Kinds ("type", one of {$types}):
            - percent: a percent off each item ("percent"). "-20%", "20%-იანი ფასდაკლება".
            - amount_off: an amount off each item ("amount_lari").
            - fixed_price: each item costs a set price ("price_lari"). "everything 50 {$currency->symbol()}".
            - buy_get: buy "buy" items, get "get" more at "get_percent" percent off (100 = free). "1+1" is buy 1 get 1 at 100; "2+1" is buy 2 get 1 at 100; "1+2" is buy 1 get 2 at 100; "second one half price" is buy 1 get 1 at 50. When they give a price for the extra items instead ("second one for 10 ₾"), put it in "get_price_lari" and leave "get_percent" null. "discount_on": which items of each group are discounted, "cheapest" (the usual: the buyer pays for the most expensive) unless they say the more expensive one is the free or cheaper one, then "priciest".
            - bundle: "quantity" items together for "price_lari". "3 for 100 {$currency->symbol()}", "3 ცალი 100 ლარად", "any 2 items together as a set for 150" (კომპლექტი / kompleqti).
            - order_discount: an order of at least "min_total_lari" gets "percent" off or "amount_lari" off.
            - free_delivery: free courier delivery, from "min_total_lari" if they say so.
            - gift: "gift_product" free with the order (from "min_total_lari" if they say so).

            Products: "all_products" true when the sale is on everything; otherwise list in "products" the catalog products it is on, by their names exactly as in the catalog. Match by meaning ("all dresses" = every product that is a dress; "джинсы" = jeans). Put words that name products you cannot find in the catalog in "unmatched".
            Dates: "starts_on" and "ends_on" only when they say when (e.g. "until Sunday" or "until the end of the week" is the coming Sunday, "from today" starts today, "this weekend" is the coming Saturday to Sunday, "today only" is today); otherwise "".
            "name": the sale's name if they give one, otherwise a short name in the language they wrote in (e.g. "1+1 კაბებზე").
            "note": conditions buyers should hear that do not fit the fields ("only for online orders"), else "". "gift_product" is "" unless the sale is a gift.
            "summary": one short sentence in the language they wrote in, saying what the sale does, on what and until when, so they can check it.
            "understood": false when the text does not describe a sale; then the rest may be null.
            Never invent numbers they did not give: use null. "discount_on" is "cheapest" unless they say otherwise.

            Catalog:
            {$catalog}
            PROMPT;

        // Claude allows at most 16 nullable fields in a schema: texts use "" for "not given" instead of null, so
        // only the numbers are nullable (an unset number and 0 mean different things, e.g. a free extra item).
        $nullable = fn (string $type): array => ['anyOf' => [['type' => $type], ['type' => 'null']]];
        $schema = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['understood', 'name', 'type', 'percent', 'amount_lari', 'price_lari', 'buy', 'get', 'get_percent', 'get_price_lari', 'discount_on', 'quantity', 'min_total_lari', 'gift_product', 'all_products', 'products', 'unmatched', 'starts_on', 'ends_on', 'note', 'summary'],
            'properties' => [
                'understood' => ['type' => 'boolean'],
                'name' => ['type' => 'string'],
                'type' => ['type' => 'string', 'enum' => PromotionType::values()],
                'percent' => $nullable('integer'),
                'amount_lari' => $nullable('number'),
                'price_lari' => $nullable('number'),
                'buy' => $nullable('integer'),
                'get' => $nullable('integer'),
                'get_percent' => $nullable('integer'),
                'get_price_lari' => $nullable('number'),
                'discount_on' => ['type' => 'string', 'enum' => ['cheapest', 'priciest']],
                'quantity' => $nullable('integer'),
                'min_total_lari' => $nullable('number'),
                'gift_product' => ['type' => 'string'],
                'all_products' => ['type' => 'boolean'],
                'products' => ['type' => 'array', 'items' => ['type' => 'string']],
                'unmatched' => ['type' => 'array', 'items' => ['type' => 'string']],
                'starts_on' => ['type' => 'string'],
                'ends_on' => ['type' => 'string'],
                'note' => ['type' => 'string'],
                'summary' => ['type' => 'string'],
            ],
        ];

        $response = app(Client::class)->messages->create(
            maxTokens: 1024,
            messages: [['role' => 'user', 'content' => mb_substr($text, 0, 1000)]],
            model: (string) config('businessos.assistant.model'),
            system: $system,
            outputConfig: OutputConfig::with(effort: 'low', format: JSONOutputFormat::with(schema: $schema)),
        );

        // What each call costs, like the chat assistant logs.
        Log::debug('Sale drafter call', ['input' => $response->usage->inputTokens, 'output' => $response->usage->outputTokens]);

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
        $read = ['understood' => true, 'all_products' => (bool) preg_match('/ყველა|ყველაფერ|ნებისმიერ|yvela|nebismier|all |any |everything|всё|все |любые/u', $lower.' ')];

        if (preg_match('/(\d+)\s*\+\s*(\d+)/u', $lower, $match) === 1) {
            $read += ['type' => 'buy_get', 'buy' => (int) $match[1], 'get' => (int) $match[2], 'get_percent' => 100];
        } elseif (preg_match('/(\d+)\s*(?:ცალი|ც\.?|items?|for|за|шт\.?)\s*(?:for|за)?\s*(\d+(?:[.,]\d+)?)\s*(?:₾|\$|€|ლარ|gel|usd|eur|dollars?|euros?|лар)/u', $lower, $match) === 1) {
            $read += ['type' => 'bundle', 'quantity' => (int) $match[1], 'price_lari' => (float) str_replace(',', '.', $match[2])];
        } elseif (preg_match('/უფასო\s*(?:მიწოდება|მიტანა)|free\s*(?:delivery|shipping)|бесплатн\w*\s*доставк/u', $lower) === 1) {
            preg_match('/(\d+(?:[.,]\d+)?)\s*(?:₾|\$|€|ლარ|gel|usd|eur|dollars?|euros?|лар)/u', $lower, $minimum);
            $read += ['type' => 'free_delivery', 'min_total_lari' => isset($minimum[1]) ? (float) str_replace(',', '.', $minimum[1]) : null, 'all_products' => true];
        } elseif (preg_match('/kompleq|komplekt|კომპლექ|ertad|ერთად|bundle|set of|набор|комплект|вместе/u', $lower) === 1 && preg_match_all('/\d+(?:[.,]\d+)?/u', $lower, $numbers) >= 2) {
            // "any 2 items together as a set for 150 lari" (also typed in Latin letters): the count, then the price.
            preg_match('/(\d+(?:[.,]\d+)?)\s*(?:₾|\$|€|ლარ|lar|gel|usd|eur|dollars?|euros?|лар)/u', $lower, $priced);
            $count = collect($numbers[0])->map(fn (string $number): int => (int) $number)->first(fn (int $number): bool => $number >= 2 && $number <= 20);
            $read += ['type' => 'bundle', 'quantity' => $count ?? 2, 'price_lari' => (float) str_replace(',', '.', $priced[1] ?? (string) max(array_map('floatval', $numbers[0])))];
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
                'get_mode' => is_numeric($read['get_price_lari'] ?? null) ? 'price' : 'percent',
                'get_percent' => $int('get_percent') ?: '100',
                'get_price' => $money('get_price_lari'),
                'discount_on' => ($read['discount_on'] ?? null) === 'priciest' ? 'priciest' : 'cheapest',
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
