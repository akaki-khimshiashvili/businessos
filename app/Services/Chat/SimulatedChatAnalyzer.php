<?php

namespace App\Services\Chat;

use App\Enums\ChatIntent;
use App\Models\Product;
use App\Services\Auth\PhoneNormalizer;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Database\Eloquent\Collection;

/**
 * Stand-in for a real AI: keyword rules in Georgian, English and Georgian typed in Latin letters
 * ("zoma", "ra girs"), plus the shop's own catalog to recognise products, sizes and colors.
 *
 * Deterministic and free, so the whole inbox flow works before an AI account is connected.
 * Only the buyer's messages are scored; the shop's own replies would otherwise skew the topic.
 */
class SimulatedChatAnalyzer implements ChatAnalyzer
{
    /**
     * Keyword stems per topic, with a weight. Matched case-insensitively anywhere in the buyer's text.
     *
     * @var array<string, array<string, int>>
     */
    private const KEYWORDS = [
        'order' => [
            'ავიღებ' => 3, 'ვიყიდი' => 3, 'ვყიდულობ' => 3, 'შევუკვეთ' => 3, 'შეკვეთ' => 2, 'გამიგზავნე' => 2, 'გამომიგზავნე' => 2,
            'გამიგზავნეთ' => 2, 'ჩამიწერე' => 2, 'დამიჯავშნე' => 2, 'დამიტოვე' => 2, 'მინდა' => 1,
            "i'll take" => 3, 'i will take' => 3, 'i want to order' => 3, 'place an order' => 3, 'order' => 2, 'buy' => 1, 'i want' => 1,
            'avigeb' => 3, 'viyidi' => 3, 'shevukvet' => 3, 'gamigzavne' => 2, 'minda' => 1,
        ],
        'size' => [
            'ზომ' => 2, 'მომერგ' => 2, 'მერგება' => 2, 'სიგრძ' => 1, 'სიმაღლ' => 1, 'წონა' => 1, 'კგ' => 1, 'დიდია' => 1, 'პატარაა' => 1,
            'size' => 2, 'fit' => 1, 'length' => 1,
            'zoma' => 2, 'momergeba' => 2,
        ],
        'price' => [
            'ფას' => 2, 'ღირს' => 2, 'რამდენი' => 1, 'რამდენია' => 2, 'ფასდაკლ' => 2, 'აქცია' => 1,
            'price' => 2, 'how much' => 2, 'cost' => 1, 'discount' => 1,
            'fasi' => 2, 'girs' => 2, 'ramdeni' => 1,
        ],
        'stock' => [
            'გაქვთ' => 2, 'გაქვს' => 2, 'მარაგ' => 2, 'დარჩა' => 2, 'ხელმისაწვდომ' => 2, 'შემოვა' => 1, 'შემოიტანთ' => 1,
            'in stock' => 2, 'available' => 2, 'do you have' => 2, 'restock' => 2,
            'gaqvt' => 2, 'gaqvs' => 2, 'darcha' => 2,
        ],
        'delivery' => [
            'მიტან' => 2, 'მიწოდ' => 2, 'კურიერ' => 2, 'გზავნით' => 2, 'რეგიონ' => 2, 'როდის მოვა' => 2, 'როდის მომივა' => 2, 'ჩამოვა' => 1,
            'delivery' => 2, 'deliver' => 2, 'shipping' => 2, 'courier' => 2,
            'mitana' => 2, 'kurier' => 2,
        ],
        'return' => [
            'დაბრუნ' => 3, 'გადაცვლ' => 3, 'გადავცვალ' => 3, 'გაცვლ' => 3, 'გავცვალ' => 3, 'შევცვალ' => 2, 'წუნ' => 3, 'დაზიან' => 3, 'არ მომერგო' => 3, 'გაფუჭ' => 3, 'ჩივილ' => 2,
            'return' => 3, 'exchange' => 3, 'refund' => 3, 'broken' => 3, 'damaged' => 3, 'wrong size' => 2,
            'dabrun' => 3, 'gadacvl' => 3,
        ],
        'info' => [
            'სად მდებარეობ' => 2, 'სად ხართ' => 2, 'სამუშაო საათ' => 2, 'ღია ხართ' => 2, 'გადახდ' => 2, 'ბარათით' => 1, 'ნაღდით' => 1, 'განვადებ' => 2,
            'where are you' => 2, 'opening hours' => 2, 'payment' => 2, 'pay by card' => 2,
        ],
    ];

    /** Colors buyers mention: stem => name to show. Stems drop the ending so "შავი", "შავს", "შავში" all match. */
    private const COLORS = [
        'შავ' => 'შავი', 'თეთრ' => 'თეთრი', 'წითელ' => 'წითელი', 'ლურჯ' => 'ლურჯი', 'მწვანე' => 'მწვანე', 'ყვითელ' => 'ყვითელი',
        'ვარდისფერ' => 'ვარდისფერი', 'ნაცრისფერ' => 'ნაცრისფერი', 'ბეჟ' => 'ბეჟი', 'ყავისფერ' => 'ყავისფერი', 'კრემისფერ' => 'კრემისფერი',
        'იისფერ' => 'იისფერი', 'ზეთისხილისფერ' => 'ზეთისხილისფერი', 'ნარინჯისფერ' => 'ნარინჯისფერი',
        'black' => 'black', 'white' => 'white', 'red' => 'red', 'blue' => 'blue', 'green' => 'green', 'yellow' => 'yellow',
        'pink' => 'pink', 'grey' => 'grey', 'gray' => 'grey', 'beige' => 'beige', 'brown' => 'brown', 'cream' => 'cream',
        'shavi' => 'შავი', 'tetri' => 'თეთრი', 'witeli' => 'წითელი', 'lurji' => 'ლურჯი',
    ];

    /** City => pattern. Georgian nouns decline ("თბილისში", "ბათუმიდან"), so patterns match the stem. */
    private const CITIES = [
        'თბილისი' => '/თბილის|tbilis/iu',
        'ბათუმი' => '/ბათუმ|batum/iu',
        'ქუთაისი' => '/ქუთაის|kutais|qutais/iu',
        'რუსთავი' => '/რუსთავ|rustav/iu',
        'გორი' => '/(?<!\p{L})(გორ(ი|ში|იდან|ის)|gori)(?!\p{L})/iu',
        'ზუგდიდი' => '/ზუგდიდ|zugdid/iu',
        'ფოთი' => '/(?<!\p{L})ფოთ(ი|ში)|(?<!\p{L})poti/iu',
        'თელავი' => '/თელავ|telav/iu',
        'ხაშური' => '/ხაშურ|khashur/iu',
        'ზესტაფონი' => '/ზესტაფონ|zestafon|zestaponi/iu',
        'სამტრედია' => '/სამტრედი|samtredi/iu',
        'მარნეული' => '/მარნეულ|marneul/iu',
        'ახალციხე' => '/ახალციხ|akhaltsikh/iu',
        'ოზურგეთი' => '/ოზურგეთ|ozurget/iu',
        'მცხეთა' => '/მცხეთ|mtskhet/iu',
        'ბორჯომი' => '/ბორჯომ|borjom/iu',
        'ქობულეთი' => '/ქობულეთ|kobulet/iu',
        'საგარეჯო' => '/საგარეჯო|sagarejo/iu',
        'კასპი' => '/(?<!\p{L})კასპ(ი|ში)|kaspi/iu',
    ];

    private const ADDRESS_MARKERS = '/(ქ\.|ქუჩ|გამზ|ჩიხ|შესახვ|კორპ|ბინა|ბ\.\s?\d|სადარბაზ|მიკრორაიონ|მკრ|დასახლ|მისამართ|address|street|\bstr\b|\bave\b|avenue|\bapt\b|qucha|gamz)/iu';

    private const PHONE_PATTERN = '/(?:\+?995[\s\-]?)?\(?5\d{2}\)?[\s\-]?\d{2}[\s\-]?\d{2}[\s\-]?\d{2}/u';

    /** Outside Georgia: any run of 8-15 digits with the usual separators, checked later by the phone normalizer. */
    private const INTERNATIONAL_PHONE_PATTERN = '/\+?\d(?:[\s\-().]?\d){7,14}/u';

    /** Georgian (Mkhedruli) letters in Latin, so a brand typed in Georgian ("რალფ ლაურენი") meets its Latin name. */
    private const GEORGIAN_TO_LATIN = [
        'ა' => 'a', 'ბ' => 'b', 'გ' => 'g', 'დ' => 'd', 'ე' => 'e', 'ვ' => 'v', 'ზ' => 'z', 'თ' => 't', 'ი' => 'i', 'კ' => 'k',
        'ლ' => 'l', 'მ' => 'm', 'ნ' => 'n', 'ო' => 'o', 'პ' => 'p', 'ჟ' => 'zh', 'რ' => 'r', 'ს' => 's', 'ტ' => 't', 'უ' => 'u',
        'ფ' => 'p', 'ქ' => 'k', 'ღ' => 'gh', 'ყ' => 'k', 'შ' => 'sh', 'ჩ' => 'ch', 'ც' => 'ts', 'ძ' => 'dz', 'წ' => 'ts', 'ჭ' => 'ch',
        'ხ' => 'kh', 'ჯ' => 'j', 'ჰ' => 'h',
    ];

    /** Spellings that sound alike reduced to one, so "ralph", "ralf" and "რალფ" all read "ralp". */
    private const SOUND_ALIKE = [
        'ph' => 'p', 'th' => 't', 'kh' => 'k', 'ck' => 'k', 'f' => 'p', 'c' => 'k', 'q' => 'k', 'w' => 'v', 'y' => 'i', 'x' => 'ks',
    ];

    /** Where one item ends and the next may begin in "A 43 and B M, C". */
    private const ITEM_SEPARATORS = '/\R+|[,;+]|(?<!\p{L})(?:და|კიდევ|ასევე|and|also|plus|da|kide|kidev|aseve)(?!\p{L})/iu';

    /** Words that add to an order already sent ("also…", "…კიდევ"). */
    private const ADDING = '/კიდევ|ასევე|დაამატ|დამიმატ|(?<![a-z])(?:also|add|too|as well|kidev|asev|damat)/iu';

    private const MAX_ITEMS = 20;

    /** Shortest Latin skeleton that may match the start of a buyer's word; shorter ones would match too much. */
    private const MIN_SKELETON_LENGTH = 4;

    public function __construct(
        private TranscriptParser $parser,
        private CurrentShop $currentShop,
        private AiTranscriptSplitter $splitter,
        private WebsiteOrderMessage $websiteOrder,
    ) {}

    public function name(): string
    {
        return 'simulated';
    }

    public function analyze(string $transcript): ChatAnalysis
    {
        $shopName = $this->currentShop->get()?->name;
        $messages = $this->parser->parse($transcript, $shopName);

        // A chat copied straight from Instagram or Messenger has no "Name:" on its lines: Claude works out who wrote what.
        // Not for a clinic: the patient did not agree to AI reading a chat pasted by the team.
        if ($this->currentShop->get()?->isClinic() !== true && ! $this->parser->namesEverySpeaker($messages)) {
            $messages = $this->splitter->split($transcript, $shopName) ?? $messages;
        }

        return $this->analyzeMessages($messages);
    }

    public function analyzeMessages(array $messages): ChatAnalysis
    {
        $buyerMessages = array_values(array_filter($messages, fn (array $message): bool => ! $message['fromShop']));
        $shopMessages = array_values(array_filter($messages, fn (array $message): bool => $message['fromShop']));
        $buyerText = implode("\n", array_column($buyerMessages, 'text'));
        $lower = mb_strtolower($buyerText);

        if ($this->currentShop->get()?->isShop() === false) {
            return $this->clinicAnalysis($messages, $buyerMessages, $buyerText, $lower);
        }

        $phone = $this->findPhone($buyerText);
        $address = $this->findAddress($buyerMessages);
        $city = $this->findCity($lower);
        $items = $this->orderedOnWebsite($buyerMessages, $shopMessages) ?: $this->findItems($buyerMessages, $lower, $shopMessages);

        $scores = $this->score($lower);

        // Contact details and a concrete item turn "I want…" into an order in progress.
        if ($scores['order'] > 0 || ($phone !== null && $address !== null)) {
            $scores['order'] += ($phone !== null ? 2 : 0) + ($address !== null ? 2 : 0) + ($items !== [] && $items[0]['size'] !== null ? 1 : 0);
        }

        [$intent, $tags, $confidence] = $this->decide($scores);

        // "M ზომაში ავიღებ" names the size for the order; it is not a separate size question.
        if ($intent === ChatIntent::Order && $items !== [] && $items[0]['size'] !== null) {
            $tags = array_values(array_filter($tags, fn (ChatIntent $tag): bool => $tag !== ChatIntent::Size));
        }

        return new ChatAnalysis(
            intent: $intent,
            tags: $tags,
            confidence: $confidence,
            language: $this->language($buyerText, $lower),
            messages: $messages,
            buyerName: $this->buyerName($buyerMessages),
            phone: $phone,
            city: $city,
            address: $address,
            items: $items,
        );
    }

    /**
     * A clinic has no products or orders: a chat is a question about a price or something else, with the buyer's name
     * and phone when they are in it.
     *
     * @param  list<array{author: string|null, fromShop: bool, text: string, time: string|null}>  $messages
     * @param  list<array{author: string|null, fromShop: bool, text: string, time: string|null}>  $buyerMessages
     */
    private function clinicAnalysis(array $messages, array $buyerMessages, string $buyerText, string $lower): ChatAnalysis
    {
        $scores = $this->score($lower);
        [$intent, , $confidence] = $this->decide(['price' => $scores['price'], 'info' => $scores['info']]);

        return new ChatAnalysis(
            intent: $intent,
            tags: [],
            confidence: $confidence,
            language: $this->language($buyerText, $lower),
            messages: $messages,
            buyerName: $this->buyerName($buyerMessages),
            phone: $this->findPhone($buyerText),
            city: null,
            address: null,
            items: [],
        );
    }

    /**
     * The items of the latest order sent from the shop's website, plus anything the buyer asked to add after it.
     *
     * @param  list<array{author: string|null, fromShop: bool, text: string, time: string|null}>  $buyerMessages
     * @param  list<array{author: string|null, fromShop: bool, text: string, time: string|null}>  $shopMessages
     * @return list<array{productId: int|null, name: string, size: string|null, color: string|null, quantity: int}>
     */
    private function orderedOnWebsite(array $buyerMessages, array $shopMessages): array
    {
        $later = [];

        foreach (array_reverse($buyerMessages) as $message) {
            $items = $this->websiteOrder->items($message['text']);

            if ($items === []) {
                if (preg_match(self::ADDING, $message['text']) === 1) {
                    array_unshift($later, $message);
                }

                continue;
            }

            if ($later !== []) {
                $added = $this->findItems($later, mb_strtolower(implode("\n", array_column($later, 'text'))), $shopMessages);

                foreach ($added as $item) {
                    if (! in_array($item['productId'], array_column($items, 'productId'), true)) {
                        $items[] = $item;
                    }
                }
            }

            return $items;
        }

        return [];
    }

    /**
     * @return array<string, int>
     */
    private function score(string $lower): array
    {
        $scores = [];

        foreach (self::KEYWORDS as $topic => $keywords) {
            $scores[$topic] = 0;

            foreach ($keywords as $keyword => $weight) {
                // Latin keywords must start a word ("fit" ≠ "outfit"); Georgian stems match inside words because of endings.
                $pattern = preg_match('/^[a-z\' ]+$/', $keyword) === 1
                    ? '/(?<![a-z])'.preg_quote($keyword, '/').'/u'
                    : '/'.preg_quote($keyword, '/').'/u';

                if (preg_match($pattern, $lower) === 1) {
                    $scores[$topic] += $weight;
                }
            }
        }

        return $scores;
    }

    /**
     * @param  array<string, int>  $scores
     * @return array{0: ChatIntent, 1: list<ChatIntent>, 2: int}
     */
    private function decide(array $scores): array
    {
        $ranked = collect($scores)
            ->map(fn (int $score, string $topic): array => ['intent' => ChatIntent::from($topic), 'score' => $score])
            ->sort(fn (array $a, array $b): int => [$b['score'], $b['intent']->priority()] <=> [$a['score'], $a['intent']->priority()])
            ->values();

        $top = $ranked[0];

        if ($top['score'] === 0) {
            return [ChatIntent::Info, [], 35];
        }

        $runnerUp = $ranked[1]['score'];
        $confidence = (int) min(96, 50 + $top['score'] * 4 + ($top['score'] - $runnerUp) * 6);

        $tags = $ranked->slice(1)
            ->filter(fn (array $entry): bool => $entry['score'] >= 2)
            ->map(fn (array $entry): ChatIntent => $entry['intent'])
            ->values()
            ->all();

        return [$top['intent'], $tags, $confidence];
    }

    /**
     * The pattern a phone number is looked for with: Georgian mobiles for Georgian shops, any international number elsewhere.
     */
    private function phonePattern(): string
    {
        return $this->currentShop->get()?->isGeorgian() === false ? self::INTERNATIONAL_PHONE_PATTERN : self::PHONE_PATTERN;
    }

    private function findPhone(string $text): ?string
    {
        if (preg_match_all($this->phonePattern(), $text, $matches) === 0) {
            return null;
        }

        foreach ($matches[0] as $candidate) {
            if (($phone = PhoneNormalizer::normalizeMobile($candidate)) !== null) {
                return $phone;
            }
        }

        return null;
    }

    /**
     * The buyer's line that looks like a street address, without the phone number in it.
     *
     * @param  list<array{author: string|null, fromShop: bool, text: string, time: string|null}>  $buyerMessages
     */
    private function findAddress(array $buyerMessages): ?string
    {
        foreach (array_reverse($buyerMessages) as $message) {
            foreach (array_reverse(preg_split('/\R/u', $message['text']) ?: []) as $line) {
                if (preg_match(self::ADDRESS_MARKERS, $line) !== 1) {
                    continue;
                }

                $line = (string) preg_replace($this->phonePattern(), '', $line);
                $line = (string) preg_replace('/^\s*(მისამართი|address)\s*[:\-]?\s*/iu', '', $line);
                $line = trim($line, " \t,.;:-");

                if (mb_strlen($line) >= 5) {
                    return mb_substr($line, 0, 200);
                }
            }
        }

        return null;
    }

    private function findCity(string $lower): ?string
    {
        if ($this->currentShop->get()?->isGeorgian() === false) {
            return null;
        }

        foreach (self::CITIES as $city => $pattern) {
            if (preg_match($pattern, $lower) === 1) {
                return $city;
            }
        }

        return null;
    }

    /**
     * Products from the shop's catalog that the buyer names, with size, color and quantity when given.
     *
     * No item is better than a wrong one: a product counts only when the buyer names it unambiguously, by its SKU or by
     * words that together fit no other product as well ("რალფ ლაურენის მაისური" is the one Ralph Lauren shirt, while
     * "Ralph Lauren" alone fits every Ralph Lauren item). Words every shirt has ("მაისური") pick nothing on their own,
     * unless the shop itself just named one of the products they fit.
     *
     * Several products named in one message are each read with their own size, color and quantity.
     *
     * @param  list<array{author: string|null, fromShop: bool, text: string, time: string|null}>  $buyerMessages
     * @param  list<array{author: string|null, fromShop: bool, text: string, time: string|null}>  $shopMessages
     * @return list<array{productId: int|null, name: string, size: string|null, color: string|null, quantity: int}>
     */
    private function findItems(array $buyerMessages, string $lower, array $shopMessages): array
    {
        /** @var Collection<int, Product> $products */
        $products = Product::query()->where('is_active', true)->with('variants')->get();

        foreach (array_reverse($buyerMessages) as $message) {
            $listed = $this->listedItems(mb_strtolower($message['text']), $products);

            if (count($listed) > 1) {
                return $listed;
            }
        }

        ['hits' => $hits, 'matches' => $matches] = $this->matchProducts($lower, $products);
        $candidates = array_column($hits, 'product');

        if ($matches === []) {
            $named = $this->namedByShop($candidates, $shopMessages);

            return $named === null ? [] : [$this->describeItem($named, $lower, true)];
        }

        // The best match, plus any other product named almost as clearly (a buyer ordering two things).
        $best = $matches[0]['score'];
        $chosen = array_filter($matches, fn (array $match): bool => $match === $matches[0] || $match['score'] >= max(1.5, $best - 0.25));

        return array_map(fn (array $match): array => $this->describeItem($match['product'], $lower, count($chosen) === 1), array_slice($chosen, 0, self::MAX_ITEMS));
    }

    /**
     * The message cut into items: each part that names a product starts one, and the parts after it ("size 43",
     * "blue") belong to it.
     *
     * @param  Collection<int, Product>  $products
     * @return list<array{productId: int|null, name: string, size: string|null, color: string|null, quantity: int}>
     */
    private function listedItems(string $lower, Collection $products): array
    {
        $groups = [];
        $before = '';

        foreach (preg_split(self::ITEM_SEPARATORS, $lower) ?: [] as $part) {
            $matches = trim($part) === '' ? [] : $this->matchProducts($part, $products)['matches'];
            $product = $matches[0]['product'] ?? null;

            if ($product !== null && ! isset($groups[$product->id])) {
                $groups[$product->id] = ['product' => $product, 'text' => trim($before.' '.$part)];
                $before = '';
            } elseif ($groups !== []) {
                $groups[array_key_last($groups)]['text'] .= ' , '.$part;
            } else {
                $before .= ' '.$part;
            }
        }

        return array_values(array_map(
            fn (array $group): array => $this->describeItem($group['product'], $group['text'], true),
            array_slice($groups, 0, self::MAX_ITEMS),
        ));
    }

    /**
     * Every product the text touches ("hits"), and those it names unambiguously, best first ("matches").
     *
     * @param  Collection<int, Product>  $products
     * @return array{hits: list<array{product: Product, score: float, keys: list<string>, sku: bool}>, matches: list<array{product: Product, score: float, keys: list<string>, sku: bool}>}
     */
    private function matchProducts(string $lower, Collection $products): array
    {
        $buyerSkeletons = array_map(
            fn (string $word): string => $this->skeleton($word),
            array_values(array_filter(preg_split('/[^\p{L}\d]+/u', $lower) ?: [], fn (string $word): bool => $word !== '')),
        );

        /** @var list<array{product: Product, score: float, keys: list<string>, sku: bool}> $hits */
        $hits = [];

        foreach ($products as $product) {
            $match = $this->productScore($product, $lower, $buyerSkeletons);

            if ($match !== null) {
                $hits[] = ['product' => $product, ...$match];
            }
        }

        // A product whose matched words another product also has (all of them) is not the one the buyer means for sure.
        $matches = array_values(array_filter($hits, fn (array $hit): bool => $hit['sku'] || collect($hits)->doesntContain(
            fn (array $other): bool => $other['product']->id !== $hit['product']->id && $this->coversKeys($other['keys'], $hit['keys']),
        )));

        usort($matches, fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return ['hits' => $hits, 'matches' => $matches];
    }

    /**
     * How clearly the text names this product: matched name words (colors excluded) plus their share of the name, and
     * the matched words as Latin skeletons. A SKU in the text is an exact match.
     *
     * A name word matches when the text contains it (without a Georgian ending), or when its Latin skeleton starts one
     * of the buyer's words, so "რალფ ლაურენის" names "Ralph Lauren".
     *
     * @param  list<string>  $buyerSkeletons
     * @return array{score: float, keys: list<string>, sku: bool}|null
     */
    private function productScore(Product $product, string $lower, array $buyerSkeletons): ?array
    {
        if ($product->sku !== null && $product->sku !== '' && str_contains($lower, mb_strtolower($product->sku))) {
            return ['score' => 10.0, 'keys' => [], 'sku' => true];
        }

        $words = $this->nameWords($product);

        if ($words === []) {
            return null;
        }

        $keys = [];

        foreach ($words as $word) {
            $skeleton = $this->skeleton($word);

            if (str_contains($lower, $this->stem($word)) || $this->startsBuyerWord($skeleton, $buyerSkeletons)) {
                $keys[] = $skeleton;
            }
        }

        $hits = count($keys);

        return $hits === 0 ? null : ['score' => $hits + $hits / count($words), 'keys' => array_values(array_unique($keys)), 'sku' => false];
    }

    /**
     * The words of a product's name that can name it: three letters or more, colors left out.
     *
     * @return list<string>
     */
    private function nameWords(Product $product): array
    {
        return array_values(array_filter(
            preg_split('/[\s\-–,]+/u', mb_strtolower($product->name)) ?: [],
            fn (string $word): bool => mb_strlen($word) >= 3 && $this->colorIn($word) === null,
        ));
    }

    /**
     * @param  list<string>  $buyerSkeletons
     */
    private function startsBuyerWord(string $skeleton, array $buyerSkeletons): bool
    {
        if (mb_strlen($skeleton) < self::MIN_SKELETON_LENGTH) {
            return false;
        }

        foreach ($buyerSkeletons as $buyerSkeleton) {
            if (str_starts_with($buyerSkeleton, $skeleton)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether every matched word of one product is also a matched word of the other.
     *
     * @param  list<string>  $otherKeys
     * @param  list<string>  $keys
     */
    private function coversKeys(array $otherKeys, array $keys): bool
    {
        foreach ($keys as $key) {
            if (! collect($otherKeys)->contains(fn (string $otherKey): bool => $this->sameWord($otherKey, $key))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The same word, also spelled in the other alphabet or with an ending ("მაისური", "მაისურის", "maisuri").
     */
    private function sameWord(string $first, string $second): bool
    {
        $shorter = min(mb_strlen($first), mb_strlen($second));

        return $first === $second || ($shorter >= self::MIN_SKELETON_LENGTH && (str_starts_with($first, $second) || str_starts_with($second, $first)));
    }

    /**
     * The product the shop itself last named in full, when only one of the candidates is named in that message.
     * "მაისური გაქვთ?" — "Ralph Lauren Custom Fit პოლო მაისური გვაქვს" — "კარგი, 1 მაისური" is that shirt.
     *
     * @param  list<Product>  $candidates
     * @param  list<array{author: string|null, fromShop: bool, text: string, time: string|null}>  $shopMessages
     */
    private function namedByShop(array $candidates, array $shopMessages): ?Product
    {
        if ($candidates === []) {
            return null;
        }

        foreach (array_reverse($shopMessages) as $message) {
            $text = mb_strtolower($message['text']);
            $named = array_values(array_filter($candidates, fn (Product $product): bool => str_contains($text, mb_strtolower($product->name))));

            if (count($named) === 1) {
                return $named[0];
            }
        }

        return null;
    }

    /**
     * A word in Latin letters with look-alike spellings merged: "Ralph" and "რალფ" both give "ralp", "Tommy" and "ტომი" "tomi".
     */
    private function skeleton(string $word): string
    {
        $latin = strtr(mb_strtolower($word), self::GEORGIAN_TO_LATIN);

        return (string) preg_replace('/(.)\1+/u', '$1', strtr($latin, self::SOUND_ALIKE));
    }

    /**
     * @return array{productId: int|null, name: string, size: string|null, color: string|null, quantity: int}
     */
    private function describeItem(Product $product, string $lower, bool $onlyItem): array
    {
        $sizes = $product->variants->pluck('size')->filter()->unique()->values();
        $colors = $product->variants->pluck('color')->filter()->unique()->values();

        // Phone digits ("599 38 12 40") must not read as size 38.
        $withoutPhones = (string) preg_replace($this->phonePattern(), ' ', $lower);
        $size = null;

        foreach ($sizes as $candidate) {
            if (preg_match('/(?<![\p{L}\d\'’])'.preg_quote(mb_strtolower((string) $candidate), '/').'(?![\p{L}\d])/u', $withoutPhones) === 1) {
                $size = (string) $candidate;

                break;
            }
        }

        $color = null;

        foreach ($colors as $candidate) {
            $stem = $this->stem(mb_strtolower((string) $candidate));

            // A color that is part of the product's own name ("შავი საღამოს კაბა") says nothing about the variant.
            if (str_contains($lower, $stem) && ! str_contains(mb_strtolower($product->name), $stem)) {
                $color = (string) $candidate;

                break;
            }
        }

        if ($color === null && $colors->count() === 1) {
            $color = (string) $colors->first();
        }

        $quantity = 1;

        if ($onlyItem && preg_match('/(\d{1,2})\s*(ცალ|ც\.|pcs|pieces|x(?![a-z]))|(?<![a-z\d])x\s?(\d{1,2})(?!\d)/u', $lower, $match) === 1) {
            // "2 ცალი" fills group 1; "x2" fills group 3.
            $quantity = max(1, min(20, (int) ($match[1] !== '' ? $match[1] : $match[3])));
        }

        return [
            'productId' => $product->id,
            'name' => $product->name,
            'size' => $size,
            'color' => $color,
            'quantity' => $quantity,
        ];
    }

    private function colorIn(string $word): ?string
    {
        foreach (self::COLORS as $stem => $color) {
            if (str_starts_with($word, $stem)) {
                return $color;
            }
        }

        return null;
    }

    /**
     * Drops a Georgian noun ending so "კაბა" also matches "კაბას", "კაბის", "კაბები".
     */
    private function stem(string $word): string
    {
        $length = mb_strlen($word);

        return $length >= 4 && preg_match('/[\x{10D0}-\x{10FF}]/u', $word) === 1 ? mb_substr($word, 0, $length - 1) : $word;
    }

    /**
     * @param  list<array{author: string|null, fromShop: bool, text: string, time: string|null}>  $buyerMessages
     */
    private function buyerName(array $buyerMessages): ?string
    {
        foreach ($buyerMessages as $message) {
            if ($message['author'] !== null) {
                return mb_substr(ltrim($message['author'], '@'), 0, 120);
            }
        }

        if (preg_match('/(?:მე ვარ|მქვია|სახელი\s*[:\-]?|my name is)\s+(\p{L}+(?:\s\p{L}+)?)/u', implode("\n", array_column($buyerMessages, 'text')), $match) === 1) {
            return $match[1];
        }

        return null;
    }

    /**
     * Georgian if the buyer writes Georgian letters, or Georgian in Latin letters ("gamarjoba", "minda").
     */
    private function language(string $text, string $lower): string
    {
        $georgian = preg_match_all('/[\x{10D0}-\x{10FF}]/u', $text);
        $latin = preg_match_all('/[a-z]/iu', $text);

        if ($georgian > 0 && $georgian >= $latin * 0.3) {
            return 'ka';
        }

        // Turkish, Azerbaijani or another language with its own Latin letters: short words like "ki" or "ara" are not Georgian there.
        if (preg_match('/[şğıəçöüñßäàéèêáíóúãõ]/iu', $text) === 1) {
            return 'en';
        }

        // Word stems, so inflections match too ("zomebia", "fasebi", "momitant").
        return preg_match('/(?<![a-z])(gamarjob|mind(a|o)|zom(a|eb|is)|fas(i|ad|eb)|girs|gaqv|gvaqv|ramden|madlob|kargi|rogor|shav|tetr|lurj|fer(i|eb|shi)|mashin|avigeb|miwodeb|mitan|momitan|kurier|qesh|nagd|gtxov|rodis|sheidzleb|momwer|dges|ki |ara )/u', $lower) === 1 ? 'ka' : 'en';
    }
}
