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
 * templates for what was asked, else the AI assistant. Praise, a tagged friend, a complaint or a question about an
 * order gets no automatic answer: those comments are the team's, as they always were.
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
    private const COMPLAINT = '/საშინელ|ცუდი|თაღლით|მოტყუ|მომატყუ|მატყუარ|სირცხვილ|უხარისხო|არ პასუხობთ|sashinel|cudi|tsudi|tag?hlit|motyue|motkue|sircxvil|\b(scam\w*|terrible|awful|worst|rude|disappointed)\b|обман|ужас|мошенник|ალიექსპრეს|თემუზე|aliexpress|\btemu\b|алиэкспресс/iu';

    /** Tells about what they bought before. */
    private const ALREADY_HAS = '/(?<!\p{L})ვიყიდე(?!\p{L})|ნაყიდი მაქვს|\bviyide\b|\bi (already )?(bought|have (this|it|one))\b|(?<!\p{L})купила?(?!\p{L})/iu';

    /** Asks for the price itself; "how much is" may be about the delivery or the warranty. */
    private const PRICE_ITSELF = '/ფას(?!დაკლ)|\b[fp]asi|\bprices?\b|цен[аыу]/iu';

    /** "Do you have it?", "is there more?": with any other word it is about something we do not recognise. */
    private const ONLY_AVAILABILITY = '/^(?:[\s\p{P}\p{S}\p{M}\d]|(?<!\p{L})(?:თუ|ეს|ესე|კიდევ|ისევ|ახლა|კი|რა|აქვს|არის|დარჩა|დარჩენილი|გაქვთ|გექნებათ|მარაგში|მარაგშია|სხვა|ფერ\p{L}*'
        .'|tu|es|kidev|isev|axla|ra|aris|darcha|darchenili|gaqvt|gakvt|maragshi|maragshia|sxva|fer\w*|is|it|this|still|in|stock|available|do|you|have|any|more|other|colou?rs?|есть|ли|в|наличии|ещё|еще|это)(?!\p{L}))+$/iu';

    public function __construct(
        private SignalReader $reader,
        private CommentTemplateText $text,
        private AssistantAllowance $allowance,
        private PromotionPricer $pricer,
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
        $topics = $this->topics($shop, $comment, $templates);
        $asked = $templates->filter(fn (CommentTemplate $template): bool => $this->calls($template, $comment, $topics));
        $usable = $asked->where('is_enabled', true)->take(self::MAX_PARTS);

        if ($usable->isEmpty()) {
            // Switched off by the owner: no answer, also not from the AI.
            return $asked->isEmpty() && ($topics !== [] || str_contains($comment, '?')) ? $this->aiAnswer($shop) : null;
        }

        /** @var Collection<int, Product> $products */
        $products = Product::query()->with('variants')->whereKey($productIds)->where('is_active', true)->get();
        $product = $products->count() === 1 ? $products->first() : null;
        $parts = [];
        $titles = [];
        $asksWhich = false;

        foreach ($usable as $template) {
            if ($product === null && CommentTemplateText::needsProduct($template->body)) {
                $asksWhich = true;

                continue;
            }

            $part = $this->text->fill($template->body, $shop, $product, $buyerName);

            if ($part !== null) {
                $parts[] = $part;
                $titles[] = $template->title;
            }
        }

        if ($asksWhich) {
            $parts[] = $this->whichItem($shop, $products);
        }

        // The product has no description, no price…: the assistant may still know, else a person answers.
        if ($parts === []) {
            return $this->aiAnswer($shop);
        }

        $greeting = $this->text->fill($shop->commentReplies()['greeting'], $shop, $product, $buyerName);

        return new CommentAnswer(
            $titles === [] ? CommentAnswer::WHICH_ITEM : CommentAnswer::TEMPLATE,
            implode("\n", array_values(array_unique(array_filter([$greeting, ...$parts])))),
            $titles,
        );
    }

    /**
     * @param  Collection<int, CommentTemplate>  $templates
     * @return list<CommentTopic>
     */
    private function topics(Shop $shop, string $comment, Collection $templates): array
    {
        // "Free delivery?" is no price question, though in Georgian the word for free has "price" in it.
        $signals = $this->reader->read((string) preg_replace('/უფასო|\bufaso/iu', ' ', $comment), ...$shop->kinds());
        $byWords = $templates->contains(fn (CommentTemplate $template): bool => $template->topic === null && $this->calls($template, $comment, []));
        $others = fn (LeadSignal ...$except): bool => $byWords
            || array_any($signals, fn (LeadSignal $signal): bool => CommentTopic::of($signal) !== null && ! in_array($signal, $except, true));

        // "Do you have…" and "how much is…" only say what is asked when nothing else in the comment does.
        if ($others(LeadSignal::NamedProduct) || preg_match(self::ONLY_AVAILABILITY, $comment) !== 1) {
            $signals = array_filter($signals, fn (LeadSignal $signal): bool => $signal !== LeadSignal::NamedProduct);
        }

        if (preg_match(self::PRICE_ITSELF, (string) preg_replace('/უფასო|\bufaso/iu', ' ', $comment)) !== 1 && $this->priceIsOfSomethingElse($comment, $signals, $byWords)) {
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
    private function priceIsOfSomethingElse(string $comment, array $signals, bool $byWords): bool
    {
        return in_array(LeadSignal::AsksDelivery, $signals, true)
            || (preg_match('/რამდენია|ramdenia/iu', $comment) === 1 && preg_match('/ღირს|ჯდება|girs|ghirs|jdeba/iu', $comment) !== 1
                && ($byWords || in_array(LeadSignal::AsksSize, $signals, true)));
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

        if (preg_match(self::COMPLAINT, $comment) === 1 || $this->reader->isAboutSomethingElse($comment, ...$shop->kinds())) {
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
    private function whichItem(Shop $shop, Collection $products): string
    {
        $locale = $shop->isGeorgian() ? 'ka' : 'en';

        if ($products->isEmpty()) {
            return __('Which item are you interested in? Send us its name or a photo and we will answer.', [], $locale);
        }

        $lines = $products->take(6)->map(function (Product $product) use ($locale): string {
            $price = $this->pricer->unitPrice($product);

            return '• '.$product->name.($price > 0 ? ' — '.Money::format($price, $locale) : '');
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
