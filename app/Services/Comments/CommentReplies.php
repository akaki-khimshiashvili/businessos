<?php

namespace App\Services\Comments;

use App\Enums\CommentTopic;
use App\Enums\LeadSignal;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\CommentTemplate;
use App\Models\Product;
use App\Models\Shop;
use App\Services\Assistant\AssistantAllowance;
use App\Services\Catalog\PromotionPricer;
use App\Services\Leads\SignalReader;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Decides what an online shop answers, as a direct message, to someone who commented under its post: the owner's
 * templates for a simple question (price, sizes, delivery, payment, ordering), and the AI assistant for a simple one that
 * has no template. Everything else gets no automatic answer: those comments are the team's, as they always were.
 *
 * Only decides: AnswerComment sends it.
 */
class CommentReplies
{
    /** Marks the message in the chat, so it is not taken for the assistant introducing itself. */
    public const TAG = 'comment_reply';

    /** One message answers at most this many questions, and one person gets at most this many a day. */
    private const MAX_PARTS = 3;

    private const MAX_A_DAY = 3;

    /** Older comments (an account just connected, a late delivery from Meta) are not suddenly answered. */
    private const MAX_AGE_HOURS = 24;

    /** Angry or accusing: a person answers. */
    private const COMPLAINT = '/საშინელ|ცუდი|თაღლით|მოტყუ|მომატყუ|მატყუარ|სირცხვილ|უხარისხო|არ პასუხობთ|sashinel|cudi|tsudi|tag?hlit|motyue|motkue|sircxvil|\b(scam\w*|terrible|awful|worst|rude|disappointed)\b|обман|ужас|мошенник|ალიექსპრეს|არ ღირს(?!.*\?)|\bar girs(?!.*\?)|თემუზე|aliexpress|\btemu\b|алиэкспресс/iu';

    /** Tells about what they bought before. */
    private const ALREADY_HAS = '/(?<!\p{L})ვიყიდე(?!\p{L})|ნაყიდი მაქვს|\bviyide\b|\bi (already )?(bought|have (this|it|one))\b|(?<!\p{L})купила?(?!\p{L})/iu';

    /** Taking part in a giveaway ("I want to win"), or praising the price: nothing is asked. */
    private const NOTHING_ASKED = '/გათამაშებ|მოვიგ|მომაგებინ|გამიმართლ|მონაწილეობ|ვმონაწილ|gatamasheb|\bmovig|monawileob|vmonawil|\b(giveaway|to win)\b|розыгрыш|участвую'
        .'|(კარგი|მისაღები|ნორმალური|მაგარი|საუკეთესო|სუპერ|დაბალი|იდეალური|kargi|misagebi|magari|super|great|good|nice|хорошая|отличная) (ფას|[fp]as|price|цен)[^?]*$/iu';

    /** "I want to thank you", "I want to know": not wanting the product. */
    private const WANTS_TO_SAY = '/(?:მინდა|minda|хочу) (?:გითხრა|მადლობ|გავიგო|ვიცოდე|ვიკითხო|შეგეკითხო|გკითხო|გილოცო|gitxra|madlob|gavigo|vicode|vikitxo|shegekitxo|сказать|узнать|спросить|поблагодар)\p{L}*/iu';

    /** Words with "price" in them that do not ask the price of the product. */
    private const NOT_THE_PRICE = '/ფასდაკლებ\p{L}*|\bfasdakleb\w*|\bdiscounts?\b|скидк\p{L}*|(?:შედის|ითვლება|შევა) ფასში|ფასში (?:შედის|ითვლება|შევა)|(?:shedis|itvleba) fasshi|fasshi (?:shedis|itvleba)|included in the price|входит в (?:цену|стоимость)/iu';

    /** The price of the delivery, said in one phrase. */
    private const DELIVERY_PRICE = '/(?:მიტანის|მოტანის|მიწოდების|კურიერის|გაგზავნის|გზავნის|mitanis|motanis|miwodebis|mitsodebis|kurieris|gagzavnis) (?:ღირებულებ\p{L}*|ფას\p{L}*|[fp]as\w*|girebuleb\w*)|(?:ფასი|[fp]asi) (?:მიტანის|მიწოდების|mitanis|miwodebis)'
        .'|რა ფასად (?=(?:\p{L}+ )?ა?გზავნით)|ra fasad (?=(?:\w+ )?a?gzavnit)|(?:delivery|shipping) (?:price|cost|fee)s?|(?:price|cost) (?:of|for) (?:the )?(?:delivery|shipping)|(?:цена|стоимость) доставки/iu';

    /** Asks whether there is delivery; "how much" beside it is then about the product. */
    private const ASKS_IF_DELIVERS = '/(?<!\p{L})(?:აგზავნით|გზავნით|მოგაქვთ|მოიტანთ|agzavnit|gzavnit|mogaqvt|moitant)(?!\p{L})|(?:მიტანა|მიწოდება|კურიერი|mitana|miwodeba|kurieri) (?:გაქვთ|აქვს|არის|gaqvt|gakvt|aqvs|aris)|\b(?:do|can) you (?:ship|deliver)|доставляете|доставка есть|есть доставка/iu';

    /** Bulk buying and sending abroad: the usual price and delivery fee would be a wrong answer. */
    private const OTHER_TERMS = '/საბითუმო\p{L}*|\bsabitumo\w*|\bwholesale\b|\bin bulk\b|опт(?:ом|ов\p{L}*)(?!\p{L})'
        .'|საზღვარგარ\p{L}*|საზღვარს გარეთ|უცხოეთ\p{L}*|ევროპა(?:ში|შიც)|გერმანიაში|იტალიაში|საბერძნეთში|ესპანეთში|საფრანგეთში|პოლონეთში|ინგლისში|ამერიკაში|თურქეთში|რუსეთში|ისრაელში|სომხეთში|აზერბაიჯანში'
        .'|\b(?:sazgvargaret|sazghvargaret|ucxoet\w*|evropashi|germaniashi|italiashi|saberdznetshi|espanetshi|amerikashi|turqetshi|rusetshi|israelshi)\b'
        .'|\b(?:abroad|international(?:ly)?|worldwide|overseas|europe|germany|italy|greece|spain|france|poland|usa|uk|turkey|israel|armenia)\b|за границу|в (?:европу|германию|италию|россию|израиль|турцию|армению)/iu';

    /** With delivery: when it comes, not what it costs. */
    private const DELIVERY_TIME = '/რამდენ\p{L}* (?:დღე|ხან|საათ|დრო)\p{L}*|რა დრო\p{L}*|რა ვადა\p{L}*|(?<!\p{L})როდის(?!\p{L})|დღესვე|იმავე დღეს|\bramden\w* (?:dg|xan|saat|dro)\w*|\brodis\b|\bdgesve\b|\bhow (?:long|fast|soon|many days)\b|\bwhen\b|\bsame day\b|сколько дней|как долго|как быстро|(?<!\p{L})когда(?!\p{L})/iu';

    private const TODAY = '/(?<!\p{L})(?:დღეს|ხვალ|ხვალამდე)(?!\p{L})|\b(?:dges|xval|today|tomorrow)\b|сегодня|завтра/iu';

    private const FREE = '/უფასო|\bufaso/iu';

    private const NEW_CLAUSE = '/[?!.,;:\n]+|(?<!\p{L})(?:და|ასევე|თან|da|aseve|and|also|plus|и|а)(?!\p{L})/iu';

    /** Someone writing English or Russian, not Georgian in Latin letters. */
    private const FOREIGN = '/\p{Cyrillic}|\b(?:how|much|price|cost|size|sizes|colou?rs?|you|have|can|want|delivery|deliver|ship|shipping|available|stock|the|this|please|pls|order|buy|pay|card|where|what|when|does|warranty|gold|silver|still|need)\b/iu';

    /** Asks for the price itself; "how much is" may be about the delivery or the warranty. */
    private const PRICE_ITSELF = '/ფას(?!დაკლ)|\b[fp]asi|\bprices?\b|цен[аыу]/iu';

    /** "Do you have it?", "is there more?": with any other word it is about something we do not recognise. */
    private const ONLY_AVAILABILITY = '/^(?:[\s\p{P}\p{S}\p{M}\d]|(?<!\p{L})(?:თუ|ეს|ესე|კიდევ|ისევ|ახლა|კი|რა|აქვს|არის|დარჩა|დარჩენილი|გაქვთ|გექნებათ|მარაგში|მარაგშია|სხვა'
        .'|tu|es|kidev|isev|axla|ra|aris|darcha|darchenili|gaqvt|gakvt|maragshi|maragshia|sxva|is|it|this|still|in|stock|available|do|you|have|any|more|other|есть|ли|в|наличии|ещё|еще|это)(?!\p{L}))+$/iu';

    public function __construct(
        private SignalReader $reader,
        private CommentTemplateText $text,
        private AssistantAllowance $allowance,
        private PromotionPricer $pricer,
        private ReadyCommentTemplates $ready,
        private UnderstoodComment $understood,
    ) {}

    /**
     * What to answer the comments this person wrote since the shop last wrote to them; null when it is left to the team.
     */
    public function answerTo(ChatConversation $conversation, Shop $shop): ?CommentAnswer
    {
        $settings = $shop->commentReplies();
        $comment = $conversation->answerableComment();

        if (! $shop->isShop() || ! $settings['on'] || $comment === null || $conversation->isBlockedFromAi() || $conversation->personWroteRecently()
            || ! $this->isRecent(Carbon::parse($comment['at']), $settings['since'])) {
            return null;
        }

        $comments = $this->unanswered($conversation);

        if ($comments === []) {
            return null;
        }

        $last = $comments[array_key_last($comments)];
        $productIds = $last['productIds'] ?? [];

        // A post with several products, and the comment names one of them.
        if (count($productIds) > 1) {
            $named = array_values(array_intersect($productIds, array_filter(array_column($conversation->extracted['items'] ?? [], 'productId'))));
            $productIds = count($named) === 1 ? $named : $productIds;
        }

        $answer = $this->answer($shop, implode("\n", array_column($comments, 'text')), $productIds, $conversation->buyer_name, $conversation->channelConnection);

        return $answer !== null && $this->maySend($conversation, $answer) ? $answer : null;
    }

    /**
     * @param  list<int>  $productIds  What the post shows
     */
    public function answer(Shop $shop, string $comment, array $productIds, ?string $buyerName, ?ChannelConnection $connection = null): ?CommentAnswer
    {
        if ($this->isForTheTeam($shop, $comment, $connection)) {
            return null;
        }

        $templates = CommentTemplate::query()->orderBy('position')->orderBy('id')->get();
        $comment = trim((string) preg_replace([self::WANTS_TO_SAY, self::DELIVERY_PRICE], [' ', ' მიტანა '], $comment));

        if ($this->needsMoreThanTemplates($shop, $comment, $templates)) {
            return null;
        }

        $topics = $this->topics($shop, $comment, $templates);
        $asked = $templates->filter(fn (CommentTemplate $template): bool => $this->calls($template, $comment, $topics));
        $usable = $asked->where('is_enabled', true)->take(self::MAX_PARTS);
        /** @var Collection<int, Product> $products */
        $products = Product::query()->with('variants')->whereKey($productIds)->where('is_active', true)->get();
        $sendsPrice = $usable->contains(fn (CommentTemplate $template): bool => in_array($template->topic, [CommentTopic::Price, CommentTopic::Order], true));

        if (! $this->understood->isWhole($comment, $products, $usable->pluck('keywords')->flatten()->all(), $sendsPrice)) {
            // Not a simple question: a person reads it, not the AI. Except for the owner's own words, which get what the
            // owner said, whatever else is written.
            $usable = $usable->filter(fn (CommentTemplate $template): bool => $template->topic === null && ! $this->ready->isReady($shop, $template));

            if ($usable->isEmpty()) {
                return null;
            }
        } elseif ($this->leavesOut($topics, $templates, $asked) && ($byAi = $this->aiAnswer($shop)) !== null) {
            // A simple question without a template: the assistant answers all of them, or the templates what they can.
            return $byAi;
        }

        // Nothing is asked, or the owner switched the answer off.
        if ($usable->isEmpty()) {
            return null;
        }

        $product = $products->count() === 1 ? $products->first() : null;
        $parts = [];
        $titles = [];
        $asksWhich = false;
        $greeting = $shop->commentReplies()['greeting'];
        $bodies = $usable->pluck('body', 'id')->all();
        $english = $this->inEnglish($shop, $comment, $greeting, $bodies);
        $locale = $english === null ? null : 'en';
        [$greeting, $bodies] = $english ?? [$greeting, $bodies];

        $inStock = $product?->variants->where('stock_qty', '>', 0);
        $soldOut = $inStock !== null && $inStock->isEmpty() && $product->variants->isNotEmpty();
        $topicsSent = [];

        foreach ($usable as $template) {
            // "Send us your phone number" for something that is sold out: a person answers.
            if ($soldOut && $template->topic === CommentTopic::Order) {
                continue;
            }

            if ($product === null && CommentTemplateText::needsProduct($template->body)) {
                $asksWhich = true;

                continue;
            }

            $part = $this->text->fill($bodies[$template->id], $shop, $product, $buyerName, $locale);

            if ($part !== null) {
                $parts[] = $part;
                $titles[] = $template->title;
                $topicsSent[] = $template->topic;
            }
        }

        if ($asksWhich) {
            $parts[] = $this->whichItem($shop, $products, $locale);
        }

        // The product has no description, no price…: the assistant may still know, else a person answers.
        if ($parts === []) {
            return $this->aiAnswer($shop);
        }

        // Meta allows nothing more until they write back: end with something easy to answer. Not after the owner's own words.
        if (! $asksWhich && $product !== null && ! $soldOut && $usable->every(fn (CommentTemplate $template): bool => $this->ready->isUnchanged($shop, $template))) {
            $parts[] = $this->closingQuestion($product, $topicsSent, $locale ?? ($shop->isGeorgian() ? 'ka' : 'en'));
        }

        $greeting = $this->text->fill($greeting, $shop, $product, $buyerName, $locale);

        return new CommentAnswer(
            $titles === [] ? CommentAnswer::WHICH_ITEM : CommentAnswer::TEMPLATE,
            implode("\n", array_values(array_unique(array_filter([$greeting, ...$parts])))),
            $titles,
        );
    }

    /**
     * @param  list<CommentTopic|null>  $sent  What the message answers already
     */
    private function closingQuestion(Product $product, array $sent, string $locale): ?string
    {
        // These end with a question or a request of their own.
        if (in_array(CommentTopic::Size, $sent, true) || in_array(CommentTopic::Order, $sent, true)) {
            return null;
        }

        $sizes = $product->variants->where('stock_qty', '>', 0)->pluck('size')->filter()->unique();

        return in_array(CommentTopic::Price, $sent, true) && $sizes->count() > 1
            ? __('We have: :options. Which one would you like?', ['options' => $sizes->implode(', ')], $locale)
            : __('Would you like to order?', [], $locale);
    }

    /**
     * @param  list<CommentTopic>  $topics
     * @param  Collection<int, CommentTemplate>  $templates
     * @param  Collection<int, CommentTemplate>  $asked  One called by its words is taken to answer what has no template
     */
    private function leavesOut(array $topics, Collection $templates, Collection $asked): bool
    {
        return array_any($topics, fn (CommentTopic $topic): bool => ! $templates->contains('topic', $topic))
            && ! $asked->contains(fn (CommentTemplate $template): bool => $template->topic === null);
    }

    /**
     * The greeting and the answers in English, for a buyer who does not write Georgian. Only while they are all the ready
     * ones: what the owner wrote is sent as written.
     *
     * @param  array<int, string>  $bodies  By template id
     * @return array{0: string, 1: array<int, string>}|null
     */
    private function inEnglish(Shop $shop, string $comment, string $greeting, array $bodies): ?array
    {
        if (! $shop->isGeorgian() || preg_match('/\p{Georgian}/u', str_replace(' მიტანა ', '', $comment)) === 1 || preg_match(self::FOREIGN, $comment) !== 1) {
            return null;
        }

        $greeting = match ($greeting) {
            '' => '',
            Shop::commentGreeting('ka') => Shop::commentGreeting('en'),
            default => null,
        };
        $bodies = array_map(fn (string $body): ?string => $this->ready->inEnglish($shop, $body), $bodies);

        return $greeting === null || in_array(null, $bodies, true) ? null : [$greeting, $bodies];
    }

    /**
     * Bulk prices, sending abroad, when the parcel comes: the ready answers would say something else than was asked. Not
     * when the owner gave an answer those very words.
     *
     * @param  Collection<int, CommentTemplate>  $templates
     */
    private function needsMoreThanTemplates(Shop $shop, string $comment, Collection $templates): bool
    {
        $signals = $this->reader->read($comment, ...$shop->kinds());
        $delivery = in_array(LeadSignal::AsksDelivery, $signals, true);
        $about = [];

        foreach ([
            self::OTHER_TERMS => true,
            self::DELIVERY_TIME => $delivery,
            self::TODAY => $delivery && ! in_array(LeadSignal::AsksPrice, $signals, true),
        ] as $pattern => $counts) {
            if ($counts && preg_match_all($pattern, $comment, $matches) > 0) {
                $about = [...$about, ...$matches[0]];
            }
        }

        $words = implode(' ', $about);

        return $about !== [] && ! $templates->contains(fn (CommentTemplate $template): bool => array_any($template->keywords, fn (string $word): bool => $this->has($words, $word)));
    }

    /**
     * @param  Collection<int, CommentTemplate>  $templates
     * @return list<CommentTopic>
     */
    private function topics(Shop $shop, string $comment, Collection $templates): array
    {
        // "Free delivery?" is no price question, though in Georgian the word for free has "price" in it.
        $priced = (string) preg_replace([self::FREE, self::NOT_THE_PRICE], ' ', $comment);
        $signals = $this->reader->read($priced, ...$shop->kinds());
        $byWords = $templates->contains(fn (CommentTemplate $template): bool => $template->topic === null && $this->calls($template, $comment, []));
        $others = fn (LeadSignal ...$except): bool => $byWords
            || array_any($signals, fn (LeadSignal $signal): bool => CommentTopic::of($signal) !== null && ! in_array($signal, $except, true));

        // "Do you have…" and "how much is…" only say what is asked when nothing else in the comment does.
        if ($others(LeadSignal::NamedProduct) || preg_match(self::ONLY_AVAILABILITY, $comment) !== 1) {
            $signals = array_filter($signals, fn (LeadSignal $signal): bool => $signal !== LeadSignal::NamedProduct);
        }

        if ($this->priceIsOfSomethingElse($shop, $priced, $signals, $byWords)) {
            $signals = array_filter($signals, fn (LeadSignal $signal): bool => $signal !== LeadSignal::AsksPrice);
        }

        $topics = array_filter(array_map(CommentTopic::of(...), $signals));

        // "What lovely colors" is praise; "colors?" is a question.
        if (! str_contains($comment, '?') && preg_match('/რისგან|რამდენ|(?<!\p{L})თუ(?!\p{L})|risgan|ramden|\btu\b/iu', $comment) !== 1 && count(preg_split('/\s+/u', trim($comment)) ?: []) > 2) {
            $topics = array_filter($topics, fn (CommentTopic $topic): bool => $topic !== CommentTopic::Details);
        }

        return array_values(array_unique($topics, SORT_REGULAR));
    }

    /**
     * "How much is the delivery?", "how long is the warranty?" (in Georgian "how much" too): not the price of the product.
     *
     * @param  array<LeadSignal>  $signals
     */
    private function priceIsOfSomethingElse(Shop $shop, string $comment, array $signals, bool $byWords): bool
    {
        if (in_array(LeadSignal::AsksDelivery, $signals, true)) {
            return ! $this->asksPriceBesideDelivery($shop, $comment);
        }

        return preg_match(self::PRICE_ITSELF, $comment) !== 1
            && (preg_match('/რამდენია|ramdenia/iu', $comment) === 1 && preg_match('/ღირს|ჯდება|girs|ghirs|jdeba/iu', $comment) !== 1
                && ($byWords || in_array(LeadSignal::AsksSize, $signals, true)));
    }

    /**
     * "How much is it and do you deliver?" asks two things; "how much is it to Batumi?" only the delivery.
     */
    private function asksPriceBesideDelivery(Shop $shop, string $comment): bool
    {
        if (preg_match('/^[\s\p{P}]*(?:ფასი|[fp]asi|price|цена)\s+(?:მიტანა|მიწოდება|mitana|miwodeba|delivery|доставка)(?!\p{L})/iu', $comment) === 1) {
            return true;
        }

        return array_any(preg_split(self::NEW_CLAUSE, $comment) ?: [], function (string $clause) use ($shop): bool {
            $signals = $this->reader->read($clause, ...$shop->kinds());

            return in_array(LeadSignal::AsksPrice, $signals, true)
                && (! in_array(LeadSignal::AsksDelivery, $signals, true) || preg_match(self::ASKS_IF_DELIVERS, $clause) === 1);
        });
    }

    /**
     * @param  list<CommentTopic>  $topics
     */
    private function calls(CommentTemplate $template, string $comment, array $topics): bool
    {
        return ($template->topic !== null && in_array($template->topic, $topics, true))
            || array_any($template->keywords, fn (string $word): bool => $this->has($comment, $word));
    }

    /**
     * A word counts from its beginning, whatever its ending ("ვერცხლ" is in "ვერცხლია?"); very short ones and numbers only
     * whole. A sign ("+", "🔥") counts when it is all they wrote.
     */
    private function has(string $comment, string $word): bool
    {
        $word = trim(mb_strtolower($word));
        $comment = trim(mb_strtolower($comment));

        if ($word === '') {
            return false;
        }

        $quoted = preg_quote($word, '/');

        if (preg_match('/[\p{L}\p{N}]/u', $word) !== 1) {
            return preg_match('/^(?:'.$quoted.'\s*)+$/u', $comment) === 1;
        }

        $whole = mb_strlen($word) <= 2 || preg_match('/^\d+$/', $word) === 1;

        return preg_match('/(?<![\p{L}\p{N}])'.$quoted.($whole ? '(?![\p{L}\p{N}])' : '').'/u', $comment) === 1;
    }

    private function isForTheTeam(Shop $shop, string $comment, ?ChannelConnection $connection): bool
    {
        // Someone is shown the post ("@nino look"): it is not said to the shop.
        $own = mb_strtolower(ltrim((string) $connection?->username, '@'));
        preg_match_all('/(?<![\w.])@([\w.]+)/u', mb_strtolower($comment), $mentions);

        if (array_any($mentions[1], fn (string $name): bool => rtrim($name, '.') !== $own)) {
            return true;
        }

        if (preg_match(self::COMPLAINT, $comment) === 1 || preg_match(self::NOTHING_ASKED, $comment) === 1 || $this->reader->isAboutSomethingElse($comment, ...$shop->kinds())) {
            return true;
        }

        if (preg_match(self::ALREADY_HAS, $comment) === 1 && ! str_contains($comment, '?')) {
            return true;
        }

        $signals = $this->reader->read($comment, ...$shop->kinds());

        // "Too expensive" is no price question, unless it is asked as one.
        return in_array(LeadSignal::Refuses, $signals, true) || (in_array(LeadSignal::TooExpensive, $signals, true) && ! str_contains($comment, '?'));
    }

    private function aiAnswer(Shop $shop): ?CommentAnswer
    {
        return $shop->commentReplies()['ai'] && $shop->aiRepliesEnabled() && $this->allowance->hasRepliesLeft($shop) ? new CommentAnswer(CommentAnswer::AI) : null;
    }

    /**
     * @param  Collection<int, Product>  $products
     */
    private function whichItem(Shop $shop, Collection $products, ?string $locale = null): string
    {
        $inEnglish = $locale === 'en' && $shop->isGeorgian();
        $locale ??= $shop->isGeorgian() ? 'ka' : 'en';

        if ($products->isEmpty()) {
            return __('Which item are you interested in? Send us its name or a photo and we will answer.', [], $locale);
        }

        $lines = $products->take(6)->map(function (Product $product) use ($locale, $inEnglish): string {
            $price = $this->pricer->unitPrice($product);

            return '• '.($inEnglish && filled($product->name_en) ? $product->name_en : $product->name).($price > 0 ? ' — '.Money::format($price, $locale) : '');
        });

        return __('Which one are you interested in?', [], $locale)."\n".$lines->implode("\n");
    }

    /**
     * The comments under the latest commented post that nobody answered yet.
     *
     * @return list<array<string, mixed>>
     */
    private function unanswered(ChatConversation $conversation): array
    {
        $comments = [];
        $post = null;

        foreach (array_reverse($conversation->currentMessages()) as $message) {
            if ($message['fromShop']) {
                break;
            }

            if (($message['comment'] ?? false) !== true) {
                continue;
            }

            $under = $message['context']['mediaId'] ?? $message['context']['postId'] ?? null;
            $post ??= [$under];

            if ($post === [$under]) {
                array_unshift($comments, $message);
            }
        }

        return $comments;
    }

    private function isRecent(Carbon $at, ?Carbon $since): bool
    {
        return $at->gt(now()->subHours(self::MAX_AGE_HOURS)) && ($since === null || $at->gte($since));
    }

    /**
     * Nobody is sent the same message twice in a day, or more than a few. Kept by the id they comment with: on Facebook the
     * chat moves to another id once they are written to, so their next comment starts a new chat.
     */
    private function maySend(ChatConversation $conversation, CommentAnswer $answer): bool
    {
        $sent = Cache::get($this->sentKey($conversation), []);

        return count($sent) < self::MAX_A_DAY && ! in_array(md5((string) $answer->text), $sent, true);
    }

    /**
     * Before sending, while the chat still has the id they commented with.
     */
    public function remember(ChatConversation $conversation, CommentAnswer $answer): void
    {
        $key = $this->sentKey($conversation);

        Cache::put($key, [...Cache::get($key, []), $answer->kind === CommentAnswer::AI ? uniqid() : md5((string) $answer->text)], now()->addDay());
    }

    private function sentKey(ChatConversation $conversation): string
    {
        return "comment-replies:{$conversation->channel_connection_id}:{$conversation->external_thread_id}";
    }
}
