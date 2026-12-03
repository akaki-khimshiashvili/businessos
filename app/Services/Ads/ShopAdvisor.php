<?php

namespace App\Services\Ads;

use Anthropic\Client;
use App\Enums\ShopRole;
use App\Models\AdAccount;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopAdvice;
use App\Services\Reports\AdInsights;
use App\Services\Reports\CustomerInsights;
use App\Services\Reports\ProductInsights;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * "What to do next": a few concrete steps for the owner, from the shop's ads, sales, stock and buyers of the last
 * 30 days. Which ads to keep, stop or give more money, which products to push, restock or discount, which buyers to
 * message.
 *
 * Claude writes them when the API key is set; otherwise, or when Claude fails, simple rules do. The latest advice is
 * kept (one row per shop) so the page opens instantly. Runs in the shop's context.
 */
class ShopAdvisor
{
    /** The period the advice looks at. */
    public const DAYS = 30;

    /** Most steps shown at once: a short list gets read. */
    public const MAX_ITEMS = 5;

    public const KINDS = ['ads', 'sell', 'stock', 'price', 'customers'];

    public function __construct(
        private Client $client,
        private AdInsights $adInsights,
        private ProductInsights $productInsights,
        private CustomerInsights $customerInsights,
    ) {}

    public function latest(): ?ShopAdvice
    {
        return ShopAdvice::query()->first();
    }

    /**
     * How many more times the AI may write this shop's advice this calendar month (each one is an AI call).
     */
    public function aiLeft(?ShopAdvice $advice, CarbonImmutable $now): int
    {
        $used = $advice !== null && $advice->ai_month === $now->format('Y-m') ? $advice->ai_used : 0;

        return max(0, (int) config('businessos.advisor.monthly_limit') - $used);
    }

    /**
     * Whether new advice may be written now. Without an AI key the rules write it, which costs nothing.
     */
    public function canRefresh(?ShopAdvice $advice, CarbonImmutable $now): bool
    {
        return ! $this->usesClaude() || $this->aiLeft($advice, $now) > 0;
    }

    /**
     * Writes new advice and keeps it. When this month's AI advice is used up, the current advice stays as it is.
     * $locale is the language it is written in (the owner's); null means the shop owner's own language.
     */
    public function refresh(Shop $shop, CarbonImmutable $now, ?string $locale = null): ShopAdvice
    {
        $latest = $this->latest();

        if ($latest !== null && ! $this->canRefresh($latest, $now)) {
            return $latest;
        }

        $locale ??= $this->ownerLocale($shop);
        $facts = $this->facts($shop, $now);

        $items = $this->usesClaude() && $this->aiLeft($latest, $now) > 0 ? $this->askClaude($shop, $facts, $locale) : null;
        $source = $items !== null ? 'ai' : 'rules';
        $items ??= $this->rules($facts, $locale);

        // Only advice the AI wrote counts towards the month (a failed call fell back to the free rules).
        $month = $now->format('Y-m');
        $used = $latest !== null && $latest->ai_month === $month ? $latest->ai_used : 0;

        return ShopAdvice::query()->updateOrCreate(
            ['shop_id' => $shop->id],
            [
                'items' => $items,
                'source' => $source,
                'locale' => $locale,
                'generated_at' => $now,
                'ai_month' => $month,
                'ai_used' => $used + ($source === 'ai' ? 1 : 0),
            ],
        );
    }

    /**
     * What the advice is based on: compact numbers, no pictures or links. Money in whole lari (ad spend in the ad
     * account's currency).
     *
     * @return array{shop: string, days: int, ads: array<string, mixed>|null, products: array<string, mixed>, buyers: array<string, mixed>}
     */
    public function facts(Shop $shop, CarbonImmutable $now): array
    {
        $account = AdAccount::query()->first();
        $products = $this->productInsights->build($shop, self::DAYS, true, $now);
        $buyers = $this->customerInsights->overview(self::DAYS, true, $now);

        return [
            'shop' => $shop->name,
            'days' => self::DAYS,
            'ads' => $account !== null ? $this->adFacts($this->adInsights->build($shop, $account, self::DAYS, $now)) : null,
            'products' => [
                'summary' => $this->money($products['summary'], ['revenue', 'profit']),
                'bestSellers' => $this->rows($products['bestSellers'], ['id', 'name', 'qty', 'orders', 'revenue', 'profit'], ['revenue', 'profit']),
                'askedButNotBought' => $this->rows($products['interest'], ['id', 'name', 'views', 'chats', 'orders', 'conversion']),
                'runningOut' => $this->rows($products['lowStock'], ['id', 'name', 'variant', 'stock', 'soldRecently', 'daysLeft']),
                'notSelling' => [
                    'days' => $products['unsold']['days'],
                    'count' => $products['unsold']['count'],
                    'items' => $this->rows($products['unsold']['items'], ['id', 'name', 'stock', 'daysSinceSale', 'stockValue'], ['stockValue']),
                ],
                'mostReturned' => $this->rows($products['returns'], ['id', 'name', 'returned', 'sold', 'rate']),
                'margins' => $this->rows($products['margins'] ?? [], ['id', 'name', 'qty', 'profit', 'margin'], ['profit']),
            ],
            'buyers' => [
                'summary' => $this->money($buyers['summary'], ['spentPerBuyer']),
                'segments' => $buyers['segments'],
            ],
        ];
    }

    private function usesClaude(): bool
    {
        return (string) config('services.anthropic.api_key') !== '';
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return list<array{kind: string, title: string, detail: string, productId: int|null}>|null null when Claude did not answer usefully
     */
    private function askClaude(Shop $shop, array $facts, string $locale): ?array
    {
        $language = match ($locale) {
            'ka' => 'Georgian',
            'ru' => 'Russian',
            default => 'English',
        };

        try {
            $response = $this->client->beta->messages->create(
                maxTokens: 8000,
                messages: [['role' => 'user', 'content' => "The shop's numbers for the last ".self::DAYS." days (JSON):\n".json_encode($facts, JSON_UNESCAPED_UNICODE)]],
                model: (string) config('businessos.advisor.model'),
                fallbacks: 'default',
                outputConfig: ['effort' => (string) config('businessos.advisor.effort'), 'format' => ['type' => 'json_schema', 'schema' => $this->schema()]],
                system: $this->instructions($language),
                betas: ['server-side-fallback-2026-07-01'],
                requestOptions: ['timeout' => 120],
            );
        } catch (\Throwable $exception) {
            Log::warning('Shop advice from Claude failed, rules used instead', ['shop' => $shop->id, 'error' => $exception->getMessage()]);

            return null;
        }

        if ($response->stopReason === 'refusal') {
            return null;
        }

        $text = '';

        foreach ($response->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        $answer = json_decode($text, true);

        if (! is_array($answer) || ! is_array($answer['items'] ?? null)) {
            Log::warning('Shop advice from Claude came back in an unexpected shape', ['shop' => $shop->id, 'stop' => $response->stopReason]);

            return null;
        }

        $known = Product::query()->pluck('id')->all();
        $items = [];

        foreach (array_slice($answer['items'], 0, self::MAX_ITEMS) as $item) {
            if (! is_array($item) || ! in_array($item['kind'] ?? null, self::KINDS, true) || ! is_string($item['title'] ?? null) || ! is_string($item['detail'] ?? null)) {
                continue;
            }

            $productId = is_int($item['productId'] ?? null) && in_array($item['productId'], $known, true) ? $item['productId'] : null;
            $items[] = ['kind' => $item['kind'], 'title' => trim($item['title']), 'detail' => trim($item['detail']), 'productId' => $productId];
        }

        return $items === [] ? null : $items;
    }

    private function instructions(string $language): string
    {
        return <<<TEXT
            You advise the owner of a small online shop in Georgia that sells through Instagram, Facebook and its own website.
            Buyers mostly write to the shop in direct messages and order there; ads usually aim to start such chats.

            From the numbers you get, write the few steps that would bring the most sales or save the most money in the
            coming weeks, most important first (at most five). Each step is something the owner can do this week:
            - ads: which ad to stop, change, or give more budget, and which product to advertise next (cost per message,
              orders and revenue from an ad's chats matter more than clicks or likes);
            - sell: products many people ask about but few buy (price, photos, sizes?), or that do not sell and tie up money;
            - stock: best sellers that are about to run out;
            - price: products with a thin margin or a price that seems to block sales;
            - customers: buyers slipping away or lost who are worth a message, or a way to get repeat orders.

            Rules:
            - Use only the numbers given. Name the product or ad and the number that shows the problem. Never invent data.
            - Skip what the data cannot support (for example no ads advice without ads data). Fewer good steps beat filler.
            - When a step is about one product, give its id as productId; otherwise null.
            - Money in the facts is in whole lari (GEL) unless an ad account says another currency.
            - Write in {$language}, plainly, the way a shop owner talks: a title of at most 8 words and one or two
              short sentences of detail. No jargon like ROAS or CTR.
            TEXT;
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'kind' => ['type' => 'string', 'enum' => self::KINDS],
                            'title' => ['type' => 'string'],
                            'detail' => ['type' => 'string'],
                            'productId' => ['anyOf' => [['type' => 'integer'], ['type' => 'null']]],
                        ],
                        'required' => ['kind', 'title', 'detail', 'productId'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['items'],
            'additionalProperties' => false,
        ];
    }

    /**
     * The same kind of steps from fixed rules, when Claude is not available.
     *
     * @param  array<string, mixed>  $facts
     * @return list<array{kind: string, title: string, detail: string, productId: int|null}>
     */
    public function rules(array $facts, string $locale): array
    {
        $items = [];
        $ads = $facts['ads'];
        $products = $facts['products'];

        if ($ads !== null) {
            $byId = collect($this->rowsOf($ads['ads']))->keyBy('id');
            $highlights = is_array($ads['highlights']) ? $ads['highlights'] : [];
            $wasteful = isset($highlights['wasteful']) ? $byId->get($highlights['wasteful']) : null;
            $bestId = $highlights['mostOrders'] ?? $highlights['cheapestMessages'] ?? null;
            $best = $bestId !== null ? $byId->get($bestId) : null;

            if ($wasteful !== null) {
                $items[] = $this->item('ads', __('Stop or change “:ad”', ['ad' => $wasteful['name']], $locale),
                    __('It cost :spend :currency in :days days and brought no orders.', ['spend' => $wasteful['spend'], 'currency' => $ads['currency'], 'days' => $facts['days']], $locale),
                    $wasteful['productId']);
            }

            if ($best !== null && $best['id'] !== ($wasteful['id'] ?? null)) {
                $items[] = $this->item('ads', __('Give more budget to “:ad”', ['ad' => $best['name']], $locale),
                    $best['orders'] > 0
                        ? __('Its chats brought :orders orders worth :revenue GEL.', ['orders' => $best['orders'], 'revenue' => $best['revenue']], $locale)
                        : __('It brings messages the cheapest: :cost :currency each.', ['cost' => $best['costPerMessage'], 'currency' => $ads['currency']], $locale),
                    $best['productId']);
            }
        }

        // Sold out but still selling, or about to run out at the current pace (the report lists the most urgent first).
        $runningOut = collect($this->rowsOf($products['runningOut']))
            ->first(fn (array $row): bool => ($row['stock'] === 0 && $row['soldRecently'] > 0) || ($row['daysLeft'] !== null && $row['daysLeft'] <= 14));

        if ($runningOut !== null) {
            $items[] = $this->item('stock', __('Restock :product', ['product' => trim($runningOut['name'].' '.$runningOut['variant'])], $locale),
                $runningOut['stock'] === 0
                    ? __('Sold out, though :sold sold in the last weeks: buyers who ask now go elsewhere.', ['sold' => $runningOut['soldRecently']], $locale)
                    : __('Only :stock left, enough for about :days days at the current pace.', ['stock' => $runningOut['stock'], 'days' => $runningOut['daysLeft']], $locale),
                $runningOut['id']);
        }

        $asked = $products['askedButNotBought'][0] ?? null;

        if ($asked !== null) {
            $items[] = $this->item('sell', __('Many ask about :product, few buy', ['product' => $asked['name']], $locale),
                __('Check its price, photos and sizes: people are interested but do not order.', [], $locale),
                $asked['id']);
        }

        $unsold = $products['notSelling']['items'][0] ?? null;

        if ($unsold !== null) {
            $items[] = $this->item('sell', __('Move :product with a discount or an ad', ['product' => $unsold['name']], $locale),
                __(':stock in stock, not sold for :days days.', ['stock' => $unsold['stock'], 'days' => $products['notSelling']['days']], $locale),
                $unsold['id']);
        }

        $bestSeller = $products['bestSellers'][0] ?? null;
        $advertised = $ads !== null ? collect($this->rowsOf($ads['ads']))->pluck('productId')->filter()->all() : [];

        if ($ads !== null && $bestSeller !== null && $bestSeller['id'] !== null && ! in_array($bestSeller['id'], $advertised, true)) {
            $items[] = $this->item('ads', __('Advertise :product', ['product' => $bestSeller['name']], $locale),
                __('It is your best seller (:qty sold) but has no ad.', ['qty' => $bestSeller['qty']], $locale),
                $bestSeller['id']);
        }

        $slipping = (int) (collect($this->rowsOf($facts['buyers']['segments']))->firstWhere('segment', 'slipping')['count'] ?? 0);

        if ($slipping > 0) {
            $items[] = $this->item('customers', __('Message buyers who stopped ordering', [], $locale),
                trans_choice('{1} 1 regular buyer has not ordered for a while: a short message with something new can bring them back.|[2,*] :count regular buyers have not ordered for a while: a short message with something new can bring them back.', $slipping, ['count' => $slipping], $locale),
                null);
        }

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    /**
     * @return array{kind: string, title: string, detail: string, productId: int|null}
     */
    private function item(string $kind, string $title, string $detail, ?int $productId): array
    {
        return ['kind' => $kind, 'title' => $title, 'detail' => $detail, 'productId' => $productId];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function adFacts(array $report): array
    {
        $money = ['spend', 'costPerMessage', 'revenue'];

        return [
            'currency' => $report['account']['currency'],
            'summary' => $this->money($report['summary'], $money),
            'ads' => collect($this->rowsOf($report['ads']))->take(15)->map(fn (array $ad): array => [
                ...$this->money(collect($ad)->only(['id', 'name', 'campaign', 'status', 'spend', 'impressions', 'clicks', 'clickRate', 'engagements', 'messages', 'costPerMessage', 'chats', 'orders', 'revenue', 'returnOnSpend'])->all(), $money),
                'productId' => $ad['product']['id'] ?? null,
                'product' => $ad['product']['name'] ?? null,
            ])->values()->all(),
            'highlights' => $report['highlights'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $keep
     * @param  list<string>  $money
     * @return list<array<string, mixed>>
     */
    private function rows(array $rows, array $keep, array $money = []): array
    {
        return collect($this->rowsOf($rows))->take(10)->map(fn (array $row): array => $this->money(collect($row)->only($keep)->all(), $money))->values()->all();
    }

    /**
     * Minor units (tetri) to whole lari, for the keys given.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function money(array $values, array $keys): array
    {
        foreach ($keys as $key) {
            if (is_int($values[$key] ?? null)) {
                $values[$key] = round($values[$key] / 100, 2);
            }
        }

        return $values;
    }

    /**
     * The rows of a report list (anything else in it is skipped).
     *
     * @return list<array<string, mixed>>
     */
    private function rowsOf(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private function ownerLocale(Shop $shop): string
    {
        return $shop->recipients(ShopRole::Owner)->first()->locale ?? 'ka';
    }
}
