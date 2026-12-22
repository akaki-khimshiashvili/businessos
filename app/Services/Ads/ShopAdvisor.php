<?php

namespace App\Services\Ads;

use Anthropic\Client;
use App\Enums\Currency;
use App\Enums\ShopRole;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopAdvice;
use App\Support\Money;
use App\Support\Redactor;
use App\Support\ShopMarket;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * The shop's marketing advisor: an honest review of the last 30 days (what worked, what did not), the few changes that
 * grow sales most, a ready ad campaign and a week of posts. Built from the shop's ads, posts, chats, sales and buyers
 * (see MarketingFacts). Never about stock.
 *
 * Claude writes them when the API key is set; otherwise, or when Claude fails, simple rules do. The latest advice is
 * kept (one row per shop) so the page opens instantly. Runs in the shop's context.
 */
class ShopAdvisor
{
    /** The period the advice looks at. */
    public const DAYS = 30;

    /** Most steps shown at once: a short list gets read. */
    public const MAX_ITEMS = 6;

    public const KINDS = ['ads', 'content', 'offer', 'sell', 'customers', 'channel'];

    private const CAMPAIGN_GOALS = ['messages', 'sales', 'retarget', 'awareness'];

    private const POST_FORMATS = ['reel', 'carousel', 'photo', 'story'];

    public function __construct(
        private Client $client,
        private MarketingFacts $marketingFacts,
        private CurrentShop $currentShop,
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

        return max(0, $this->aiLimit() - $used);
    }

    /**
     * How many times a month the AI may write advice for the current shop: it grows with the plan.
     */
    public function aiLimit(): int
    {
        return $this->currentShop->get()->aiAdvicePerMonth();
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

        $answer = $this->usesClaude() && $this->aiLeft($latest, $now) > 0 ? $this->askClaude($shop, $facts, $locale) : null;
        $source = $answer !== null ? 'ai' : 'rules';
        $items = $answer['items'] ?? $this->rules($facts, $locale);

        // Only advice the AI wrote counts towards the month (a failed call fell back to the free rules).
        $month = $now->format('Y-m');
        $used = $latest !== null && $latest->ai_month === $month ? $latest->ai_used : 0;

        return ShopAdvice::query()->updateOrCreate(
            ['shop_id' => $shop->id],
            [
                'items' => $items,
                'summary' => $answer['summary'] ?? null,
                'report' => $answer['report'] ?? null,
                'source' => $source,
                'locale' => $locale,
                // The rules write every language for free; the AI's advice is translated afterwards (AdviceTranslator).
                'translations' => $source === 'rules' ? $this->rulesInOtherLanguages($facts, $locale) : null,
                'generated_at' => $now,
                'ai_month' => $month,
                'ai_used' => $used + ($source === 'ai' ? 1 : 0),
            ],
        );
    }

    /**
     * The rules' advice in the app's other languages.
     *
     * @param  array<string, mixed>  $facts
     * @return array<string, array{summary: null, items: list<array<string, mixed>>, report: null}>
     */
    private function rulesInOtherLanguages(array $facts, string $locale): array
    {
        $translations = [];

        foreach (array_keys(AdviceTranslator::LANGUAGES) as $other) {
            if ($other !== $locale) {
                $translations[$other] = ['summary' => null, 'items' => $this->rules($facts, $other), 'report' => null];
            }
        }

        return $translations;
    }

    /**
     * What the advice is based on: compact numbers, no pictures or links. Money in whole units of the shop's currency (ad spend in the ad
     * account's currency). See MarketingFacts.
     *
     * @return array<string, mixed>
     */
    public function facts(Shop $shop, CarbonImmutable $now): array
    {
        return $this->marketingFacts->build($shop, $now);
    }

    private function usesClaude(): bool
    {
        return (string) config('services.anthropic.api_key') !== '';
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array{summary: string|null, items: list<array{kind: string, title: string, detail: string, steps: list<string>, impact: string|null, productId: int|null}>, report: array{worked: list<array{title: string, evidence: string}>, notWorking: list<array{title: string, evidence: string, fix: string}>, campaigns: list<array<string, mixed>>, contentPlan: list<array<string, mixed>>}}|null null when Claude did not answer usefully
     */
    private function askClaude(Shop $shop, array $facts, string $locale): ?array
    {
        $language = match ($locale) {
            'ka' => 'Georgian',
            default => 'English',
        };

        try {
            $response = $this->client->beta->messages->create(
                maxTokens: 16000,
                messages: [['role' => 'user', 'content' => "Today is {$facts['shop']['today']}. The shop's marketing numbers for the last ".self::DAYS.' days compared with the '.self::DAYS." days before (JSON):\n".json_encode($facts, JSON_UNESCAPED_UNICODE)]],
                model: (string) config('businessos.advisor.model'),
                fallbacks: 'default',
                outputConfig: ['effort' => (string) config('businessos.advisor.effort'), 'format' => ['type' => 'json_schema', 'schema' => $this->schema()]],
                system: $this->instructions($language, $shop),
                betas: ['server-side-fallback-2026-07-01'],
                requestOptions: ['timeout' => 180],
            );
        } catch (\Throwable $exception) {
            Log::warning('Shop advice from Claude failed, rules used instead', ['shop' => $shop->id, 'error' => Redactor::scrub($exception->getMessage())]);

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

        if (! is_array($answer) || ! is_array($answer['actions'] ?? null)) {
            Log::warning('Shop advice from Claude came back in an unexpected shape', ['shop' => $shop->id, 'stop' => $response->stopReason]);

            return null;
        }

        $known = Product::query()->pluck('id')->all();
        $items = [];

        foreach (array_slice($answer['actions'], 0, self::MAX_ITEMS) as $item) {
            if (! is_array($item) || ! in_array($item['kind'] ?? null, self::KINDS, true) || ! is_string($item['title'] ?? null) || ! is_string($item['detail'] ?? null)) {
                continue;
            }

            $items[] = [
                'kind' => $item['kind'],
                'title' => trim($item['title']),
                'detail' => trim($item['detail']),
                'steps' => $this->steps($item['steps'] ?? null),
                'impact' => $this->text($item['impact'] ?? null),
                'productId' => $this->knownProductId($item['productId'] ?? null, $known),
            ];
        }

        if ($items === []) {
            return null;
        }

        return [
            'summary' => $this->text($answer['summary'] ?? null),
            'items' => $items,
            'report' => [
                'worked' => $this->findings($answer['worked'] ?? null, ['title', 'evidence']),
                'notWorking' => $this->findings($answer['notWorking'] ?? null, ['title', 'evidence', 'fix']),
                'campaigns' => $this->campaigns($answer['campaigns'] ?? null, $known),
                'contentPlan' => $this->contentPlan($answer['contentPlan'] ?? null, $known),
            ],
        ];
    }

    /**
     * Up to four findings that have all the given texts.
     *
     * @param  list<string>  $keys
     * @return list<array<string, string>>
     */
    private function findings(mixed $rows, array $keys): array
    {
        $findings = [];

        foreach (array_slice(is_array($rows) ? $rows : [], 0, 4) as $row) {
            $finding = [];

            foreach ($keys as $key) {
                $value = is_array($row) ? $this->text($row[$key] ?? null) : null;

                if ($value === null) {
                    continue 2;
                }

                $finding[$key] = $value;
            }

            $findings[] = $finding;
        }

        return $findings;
    }

    /**
     * Up to two ready campaigns; the budget and days are kept within sensible bounds.
     *
     * @param  list<int>  $known  The shop's product ids
     * @return list<array<string, mixed>>
     */
    private function campaigns(mixed $rows, array $known): array
    {
        $campaigns = [];

        foreach (array_slice(is_array($rows) ? $rows : [], 0, 2) as $row) {
            if (! is_array($row) || ! in_array($row['goal'] ?? null, self::CAMPAIGN_GOALS, true) || ! is_numeric($row['dailyBudget'] ?? null) || ! is_numeric($row['days'] ?? null)) {
                continue;
            }

            $texts = [];

            foreach (['name', 'audience', 'placements', 'creative', 'caption', 'measure'] as $key) {
                $texts[$key] = $this->text($row[$key] ?? null);
            }

            if ($texts['name'] === null) {
                continue;
            }

            $campaigns[] = [
                'name' => $texts['name'],
                'goal' => $row['goal'],
                'productIds' => collect(is_array($row['productIds'] ?? null) ? $row['productIds'] : [])
                    ->filter(fn (mixed $id): bool => is_int($id) && in_array($id, $known, true))
                    ->unique()->take(3)->values()->all(),
                'audience' => $texts['audience'] ?? '',
                'placements' => $texts['placements'] ?? '',
                'dailyBudget' => max(1, min(1000, (int) round((float) $row['dailyBudget']))),
                'days' => max(1, min(60, (int) round((float) $row['days']))),
                'creative' => $texts['creative'] ?? '',
                'caption' => mb_substr($texts['caption'] ?? '', 0, 300),
                'offer' => $this->text($row['offer'] ?? null),
                'measure' => $texts['measure'] ?? '',
            ];
        }

        return $campaigns;
    }

    /**
     * Up to five posts with a real time of day.
     *
     * @param  list<int>  $known  The shop's product ids
     * @return list<array{day: string, time: string, format: string, idea: string, productId: int|null}>
     */
    private function contentPlan(mixed $rows, array $known): array
    {
        $plan = [];

        foreach (array_slice(is_array($rows) ? $rows : [], 0, 5) as $row) {
            $day = is_array($row) ? $this->text($row['day'] ?? null) : null;
            $time = is_array($row) ? $this->text($row['time'] ?? null) : null;
            $idea = is_array($row) ? $this->text($row['idea'] ?? null) : null;

            if ($day === null || $idea === null || $time === null || ! preg_match('/^\d{1,2}:\d{2}$/', $time) || ! in_array($row['format'] ?? null, self::POST_FORMATS, true)) {
                continue;
            }

            $plan[] = ['day' => $day, 'time' => $time, 'format' => $row['format'], 'idea' => $idea, 'productId' => $this->knownProductId($row['productId'] ?? null, $known)];
        }

        return $plan;
    }

    /**
     * Up to four non-empty one-line steps.
     *
     * @return list<string>
     */
    private function steps(mixed $steps): array
    {
        return collect(is_array($steps) ? $steps : [])
            ->filter(fn (mixed $step): bool => is_string($step) && trim($step) !== '')
            ->map(fn (string $step): string => trim($step))
            ->take(4)
            ->values()
            ->all();
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @param  list<int>  $known
     */
    private function knownProductId(mixed $id, array $known): ?int
    {
        return is_int($id) && in_array($id, $known, true) ? $id : null;
    }

    private function instructions(string $language, Shop $shop): string
    {
        $country = ShopMarket::country($shop);
        $currency = $shop->currency()->value;
        $seasons = $this->seasonsRule($shop);

        return <<<TEXT
            You are the marketing director a small online shop in {$country} could never afford: a senior performance marketer and social-media strategist who has grown hundreds of shops that sell through Instagram, Facebook, WhatsApp and their own website. You are reviewing one shop's last 30 days, compared with the 30 days before, and writing its owner an honest marketing review and a plan for the coming weeks.

            How these shops sell: people discover the shop through posts, reels and ads, write in direct messages or WhatsApp, ask about size, price or delivery, and order in the chat; many pay cash on delivery. Some also sell on a website or a Shopify store. Most ads aim to start conversations. The path is: attention (posts, reels, ads) → messages → orders → repeat buyers.

            Your job:
            1. Find what actually worked and should be repeated or given more: the channels, ads, posts, products, offers, days and hours that brought orders and profit — not likes.
            2. Find what is not working and is costing money or sales: ad money with no orders, chats that do not become orders, sales that gave away margin without lifting orders, channels or post types that bring attention but no buyers, returned or refused deliveries.
            3. Decide the few changes that will grow sales most in the next two to four weeks, in order of value.
            4. Plan the next ad campaign and the next week of posts so the owner can launch them today.

            Judge like a professional, using only the numbers given:
            - Money decides. Orders, revenue and profit beat messages; messages beat clicks; clicks beat reach and likes. A post with many likes and no orders did not work.
            - Compare with the previous 30 days and between channels, ads, posts and offers. Give a change in percent only when both numbers are in the data.
            - Small numbers are noise. Do not call anything a winner or a failure on one or two orders or less than about {$this->amount($shop, 100)} of spend: say it needs more time, or suggest a small test.
            - Whether an ad pays is decided by its cost per order against the product's price and profit, not by comparing it with other ads.
            - Many chats but few orders means the sale is lost in the chat: look at what buyers ask about (chat topics) and fix that — clear prices, sizes and delivery terms in the post and the first reply — before spending more on ads.
            - A sale or discount worked only if its products sold clearly more during it than in the same number of days before; otherwise it gave away margin.
            - Use the weekday and hour data of chats and orders to time posts, stories and ad budgets for when this shop's buyers are active.
            - Respect the owner's goal, monthly ad budget (in {$currency}, the shop's currency) and note when they are given. All campaign spend you plan for a month must fit in that budget. Without a budget, plan modestly (about {$this->amount($shop, 10)}–{$this->amount($shop, 30)} a day) and scale only on results.
            - {$seasons}
            - Never advise on restocking, reordering from suppliers or stock levels: the owner handles stock elsewhere. You may suggest promoting products that are not selling or that people ask about.
            - Never invent numbers, benchmarks, audience data, reply times or results that are not in the data. Audience suggestions must come from the data (the cities buyers order from, the ad audiences that worked) or be clearly framed as a test.

            Write everything in {$language}, plainly, the way a smart friend who runs marketing talks to a shop owner: short sentences, concrete, no jargon (no ROAS, CTR, CPA, CPM, funnel, conversion rate, KPI or engagement rate — say "each order from this ad cost {$this->amount($shop, 12)}" instead). Keep product, ad and campaign names exactly as given. Money in whole {$currency}.

            Fill the schema:
            - summary: two or three sentences: how the month went against the one before (revenue, orders, where they came from), the biggest opportunity and the biggest leak.
            - worked: two to four things that worked. title: at most 8 words. evidence: one sentence with the numbers that prove it.
            - notWorking: two to four things that do not work. title: at most 8 words. evidence: one sentence with the numbers. fix: one sentence on what to change.
            - actions: three to six changes for the next two weeks, the most valuable first, each about something different. kind: ads, content (posts and reels), offer (discounts, bundles, gifts, prices), sell (chats, replies, the website or product pages), customers (past buyers and people who asked but did not buy) or channel (where to sell and advertise). title: an instruction of at most 8 words that starts with a verb. detail: why, in one or two sentences with the numbers. steps: two to four concrete one-line actions (what, how much, by when). impact: the result to expect as a short phrase with a rough {$currency} amount when the numbers support it, otherwise null. productId: the product's id when the action is about one product, otherwise null.
            - campaigns: one or two ad campaigns ready to launch (none if nothing is worth advertising). name. goal: messages, sales, retarget (people who already wrote, ordered or visited) or awareness. productIds: one to three product ids from the data. audience: who and where, from the data. placements: for example "Instagram Reels and Stories". dailyBudget: {$currency} per day, a whole number. days: how many days to run it. creative: what the photo or video shows (for a video, what happens in the first three seconds). caption: the ad text ready to paste, at most 300 characters, ending with a clear invitation to write in Direct or WhatsApp. offer: the offer, or null. measure: in plain words, the result after how many days that means keep, change or stop it (for example "if after 5 days an order costs more than {$this->amount($shop, 15)}, stop it").
            - contentPlan: three to five posts for the coming week. day: the weekday. time: HH:MM, chosen from the timing data. format: reel, carousel, photo or story. idea: one or two sentences — what to show and the hook in the first line. productId: the product's id, or null.
            TEXT;
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        $text = ['type' => 'string'];
        $nullableText = ['anyOf' => [['type' => 'string'], ['type' => 'null']]];
        $nullableId = ['anyOf' => [['type' => 'integer'], ['type' => 'null']]];
        $objectOf = fn (array $properties): array => ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];

        return $objectOf([
            'summary' => $text,
            'worked' => ['type' => 'array', 'items' => $objectOf(['title' => $text, 'evidence' => $text])],
            'notWorking' => ['type' => 'array', 'items' => $objectOf(['title' => $text, 'evidence' => $text, 'fix' => $text])],
            'actions' => ['type' => 'array', 'items' => $objectOf([
                'kind' => ['type' => 'string', 'enum' => self::KINDS],
                'title' => $text,
                'detail' => $text,
                'steps' => ['type' => 'array', 'items' => $text],
                'impact' => $nullableText,
                'productId' => $nullableId,
            ])],
            'campaigns' => ['type' => 'array', 'items' => $objectOf([
                'name' => $text,
                'goal' => ['type' => 'string', 'enum' => self::CAMPAIGN_GOALS],
                'productIds' => ['type' => 'array', 'items' => ['type' => 'integer']],
                'audience' => $text,
                'placements' => $text,
                'dailyBudget' => ['type' => 'integer'],
                'days' => ['type' => 'integer'],
                'creative' => $text,
                'caption' => $text,
                'offer' => $nullableText,
                'measure' => $text,
            ])],
            'contentPlan' => ['type' => 'array', 'items' => $objectOf([
                'day' => $text,
                'time' => $text,
                'format' => ['type' => 'string', 'enum' => self::POST_FORMATS],
                'idea' => $text,
                'productId' => $nullableId,
            ])],
        ]);
    }

    /**
     * The same kind of steps from fixed rules, when Claude is not available.
     *
     * @param  array<string, mixed>  $facts
     * @return list<array{kind: string, title: string, detail: string, steps: list<string>, impact: null, productId: int|null}>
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
                        ? __('Its chats brought :orders orders worth :revenue.', ['orders' => $best['orders'], 'revenue' => Money::format((int) round($best['revenue'] * 100), $locale, Currency::tryFrom((string) ($facts['shop']['currency'] ?? '')) ?? Currency::Gel)], $locale)
                        : __('It brings messages the cheapest: :cost :currency each.', ['cost' => $best['costPerMessage'], 'currency' => $ads['currency']], $locale),
                    $best['productId']);
            }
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
                __('Not sold for :days days.', ['days' => $unsold['daysSinceSale'] ?? $products['notSelling']['days']], $locale),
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
     * @return array{kind: string, title: string, detail: string, steps: list<string>, impact: null, productId: int|null}
     */
    private function item(string $kind, string $title, string $detail, ?int $productId): array
    {
        return ['kind' => $kind, 'title' => $title, 'detail' => $detail, 'steps' => [], 'impact' => null, 'productId' => $productId];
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
        return $shop->recipients(ShopRole::Owner)->first()->locale ?? $shop->buyerLanguage();
    }

    /**
     * A whole amount in the shop's currency for a prompt: "100 GEL", "10 USD".
     */
    private function amount(Shop $shop, int $whole): string
    {
        return $whole.' '.$shop->currency()->value;
    }

    /**
     * The seasons the advisor plans for: Georgia's own calendar for Georgian shops, the shop's country's otherwise.
     */
    private function seasonsRule(Shop $shop): string
    {
        if (! $shop->isGeorgian()) {
            $country = ShopMarket::country($shop);

            return "Seasons: today's date is given. Use {$country}'s own market, public holidays and shopping seasons (gift seasons, school years, sales events such as Black Friday where they matter there). When one falls within the next six weeks and fits the shop's products, plan for it, and tell the buyer the last day to order for delivery before it. Never use Georgian holidays or Georgian places for this shop.";
        }

        return "Seasons: today's date is given. When one of these falls within the next six weeks and fits the shop's products, plan for it: New Year (31 December, the biggest gift season — gift orders peak in mid-December, so announce the last day to order for delivery before the holiday), Orthodox Christmas (7 January), Valentine's Day (14 February), Mother's Day in Georgia (3 March), International Women's Day (8 March, a big gift day), Orthodox Easter, Mariamoba (28 August), back to school (September), Tbilisoba (October), Black Friday (late November).";
    }
}
