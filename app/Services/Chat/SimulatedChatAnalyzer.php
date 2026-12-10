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

    public function __construct(
        private TranscriptParser $parser,
        private CurrentShop $currentShop,
        private AiTranscriptSplitter $splitter,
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
        if (! $this->parser->namesEverySpeaker($messages)) {
            $messages = $this->splitter->split($transcript, $shopName) ?? $messages;
        }

        return $this->analyzeMessages($messages);
    }

    public function analyzeMessages(array $messages): ChatAnalysis
    {
        $buyerMessages = array_values(array_filter($messages, fn (array $message): bool => ! $message['fromShop']));
        $buyerText = implode("\n", array_column($buyerMessages, 'text'));
        $lower = mb_strtolower($buyerText);

        $phone = $this->findPhone($buyerText);
        $address = $this->findAddress($buyerMessages);
        $city = $this->findCity($lower);
        $items = $this->findItems($lower);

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
     * @return list<array{productId: int|null, name: string, size: string|null, color: string|null, quantity: int}>
     */
    private function findItems(string $lower): array
    {
        /** @var Collection<int, Product> $products */
        $products = Product::query()->where('is_active', true)->with('variants')->get();

        $matches = [];

        foreach ($products as $product) {
            $score = $this->productScore($product, $lower);

            if ($score !== null) {
                $matches[] = ['product' => $product, 'score' => $score];
            }
        }

        usort($matches, fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        if ($matches === []) {
            return [];
        }

        // The best match, plus any other product named almost as clearly (a buyer ordering two things).
        $best = $matches[0]['score'];
        $chosen = array_filter($matches, fn (array $match): bool => $match === $matches[0] || $match['score'] >= max(1.5, $best - 0.25));

        return array_map(fn (array $match): array => $this->describeItem($match['product'], $lower, count($chosen) === 1), array_slice($chosen, 0, 3));
    }

    /**
     * How clearly the text names this product: matched name words (colors excluded) plus their share of the name.
     * A SKU in the text is an exact match.
     */
    private function productScore(Product $product, string $lower): ?float
    {
        if ($product->sku !== null && $product->sku !== '' && str_contains($lower, mb_strtolower($product->sku))) {
            return 10.0;
        }

        $words = array_values(array_filter(
            preg_split('/[\s\-–,]+/u', mb_strtolower($product->name)) ?: [],
            fn (string $word): bool => mb_strlen($word) >= 3 && $this->colorIn($word) === null,
        ));

        if ($words === []) {
            return null;
        }

        $hits = 0;

        foreach ($words as $word) {
            if (str_contains($lower, $this->stem($word))) {
                $hits++;
            }
        }

        return $hits === 0 ? null : $hits + $hits / count($words);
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

        return preg_match('/(?<![a-z])(gamarjoba|minda|zoma|fasi|girs|gaqvt|ramdeni|madloba|kargi|ki |ara |rogor)/u', $lower) === 1 ? 'ka' : 'en';
    }
}
