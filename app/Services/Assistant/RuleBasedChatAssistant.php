<?php

namespace App\Services\Assistant;

use App\Enums\ChatIntent;
use App\Enums\HandoffReason;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Services\Chat\ChatPresenter;
use App\Support\Tenancy\CurrentShop;

/**
 * The assistant without an AI service: it answers questions with the same replies the team sees as suggestions
 * (live prices, stock, sizes, delivery), asks for missing order details, and passes everything else to a person.
 *
 * What it may do on its own (the owner's choice): answer questions and collect order details.
 * A person confirms orders, and handles returns and complaints.
 */
class RuleBasedChatAssistant implements ChatAssistant
{
    private const WHICH_ITEM = 'which_item';

    /** Marks the question asking for a screenshot or the model of a video's item. */
    private const WHICH_VIDEO_ITEM = 'which_video_item';

    /** Below this, the analyzer is guessing: better a person than a wrong answer. */
    private const MIN_CONFIDENCE = 35;

    /**
     * "I want a person": Georgian, Georgian in Latin letters, English, Russian. Matched at the start of a word.
     */
    private const PERSON_WORDS = [
        'ოპერატორ', 'ადამიან', 'ცოცხალ', 'მენეჯერ', 'კონსულტანტ', 'თანამშრომელ',
        'operator', 'adamian', 'menejer',
        'human', 'real person', 'a person', 'agent', 'manager', 'representative', 'someone real', 'talk to someone',
        'оператор', 'человек', 'менеджер', 'консультант',
    ];

    /** Words that mean a person who answers. With any way of asking for one, the buyer wants a person. */
    private const WHO_ANSWERS = 'ოპერატორ|ადამიან|ცოცხალ|operator|adamian|human|real person|a person|an agent|someone real|representative|оператор|человек';

    /** Words that are as often the topic of a question ("how many employees can I add?"): a person only when asked to talk to them. */
    private const STAFF = 'მენეჯერ|კონსულტანტ|თანამშრომელ|menejer|manager|agent|менеджер|консультант';

    /** Asking to be put through or talked to. */
    private const CONTACT = 'დამაკავშირ|დამალაპარაკ|ლაპარაკ|საუბარ|სასაუბრ|გადამრთ|გადამამისამართ|დამიძახ|დამირეკ|მიპასუხ|laparak|saubar|damakavshir|damalaparak|mipasu|gadamrt|talk|speak|connect|transfer|поговорить|соедин|позов|переключ';

    /** Wanting something: enough next to a word for who answers, not next to a staff word ("I want to add an employee"). */
    private const WANT = 'მინდა|მსურს|მჭირდება|მომეცით|minda|mchirdeba|want|need|get me|хочу|нужен';

    /** Two or more, before "people". */
    private const HOW_MANY = '(?:(?<!\d)(?:[2-9]|[1-9]\d+)|(?<!\p{L})(?:ორ|სამ|ოთხ|ხუთ|ექვს|შვიდ|რვა|ცხრა|ათ|ოც|რამდენიმე|ori?|sami?|otxi?|xuti?|ati?|oci?|two|three|four|five|ten|двух|трех|трёх|пять|десять|несколько)ი?)';

    public function __construct(private ChatPresenter $presenter, private CurrentShop $currentShop) {}

    public function decide(ChatConversation $conversation): AssistantDecision
    {
        // A clinic or responder customer gets nothing made up from a product catalog: without Claude, a person answers, and the
        // patient is told so in neutral words (the handover line).
        if ($this->currentShop->get()?->isShop() === false) {
            return AssistantDecision::handOff(self::asksForPerson($this->latestBuyerText($conversation)) ? HandoffReason::Requested : HandoffReason::Unsure);
        }

        if (self::asksForPerson($this->latestBuyerText($conversation))) {
            return AssistantDecision::handOff(HandoffReason::Requested);
        }

        if ($conversation->intent === ChatIntent::Return) {
            return AssistantDecision::handOff(HandoffReason::Return);
        }

        // A video nothing recognised: ask for a screenshot or the model, once.
        $aboutVideo = $this->askAboutUnknownVideo($conversation);

        if ($aboutVideo !== null) {
            return $aboutVideo;
        }

        // A photo, story or post the products could not be matched to: ask once which item it is, then pass it on.
        if ($this->pointsAtUnknownItem($conversation)) {
            return $this->alreadyAsked($conversation, self::WHICH_ITEM)
                ? AssistantDecision::handOff(HandoffReason::Unsure)
                : new AssistantDecision(__('Thank you! Which item is it? Write its name, or send a link or a screenshot of the post.', [], $conversation->buyerLocale()), tag: self::WHICH_ITEM);
        }

        if ($conversation->confidence < self::MIN_CONFIDENCE) {
            return AssistantDecision::handOff(HandoffReason::Unsure);
        }

        ['reply' => $reply, 'missing' => $missing] = $this->presenter->draft($conversation);

        // Buying: ask for what is missing; once everything is there, a person confirms the order.
        if ($conversation->intent === ChatIntent::Order) {
            return $missing === [] ? AssistantDecision::handOff(HandoffReason::OrderReady) : AssistantDecision::answer($reply);
        }

        return trim($reply) === '' ? AssistantDecision::handOff(HandoffReason::Unsure) : AssistantDecision::answer($reply);
    }

    /**
     * The buyer sent a video (or shared a reel) that could not be looked at (no frames, no Claude) and no product was
     * recognised in, and their words name none either: the buyer is asked once for a screenshot or the model's name; a
     * second unknown video goes to a person. Null when this is not the case. The Claude assistant asks the same way.
     */
    public function askAboutUnknownVideo(ChatConversation $conversation): ?AssistantDecision
    {
        $latest = $this->latestBuyerMessages($conversation);
        $showsVideo = collect($latest)->contains(fn (array $message): bool => collect($message['media'] ?? [])->contains(fn (array $media): bool => $media['type'] === 'video')
            || ($message['context']['kind'] ?? null) === 'reel_share');

        // Claude watched it (it says what it shows): the assistant answers from that instead.
        if (! $showsVideo
            || collect($latest)->contains(fn (array $message): bool => ($message['productIds'] ?? []) !== [] || is_string($message['seen'] ?? null) || is_string($message['context']['shows'] ?? null))
            || $this->namesAProduct(implode(' ', array_column($latest, 'text')))) {
            return null;
        }

        return $this->alreadyAsked($conversation, self::WHICH_VIDEO_ITEM)
            ? AssistantDecision::handOff(HandoffReason::Unsure)
            : new AssistantDecision(__('Thanks for the video! I cannot always tell the item from a video: please write the name or model of the item you want, or send a screenshot of it.', [], $conversation->buyerLocale()), tag: self::WHICH_VIDEO_ITEM);
    }

    /**
     * Whether the buyer's words point at one of the shop's products (by its name or English name, matched loosely).
     */
    private function namesAProduct(string $text): bool
    {
        $stems = collect(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [])
            ->filter(fn (string $word): bool => mb_strlen($word) >= 4)
            ->map(fn (string $word): string => mb_substr($word, 0, 4))
            ->unique();

        if ($stems->isEmpty()) {
            return false;
        }

        return Product::query()->where('is_active', true)->get(['name', 'name_en'])
            ->contains(fn (Product $product): bool => $stems->contains(fn (string $stem): bool => str_contains(mb_strtolower($product->name.' '.$product->name_en), $stem)));
    }

    /**
     * The buyer just showed something (a photo, a story, a shared post) and no product was recognised in it or in the words.
     */
    private function pointsAtUnknownItem(ChatConversation $conversation): bool
    {
        if ($conversation->extracted['items'] !== []) {
            return false;
        }

        foreach ($this->latestBuyerMessages($conversation) as $message) {
            $showsPicture = collect($message['media'] ?? [])->contains(fn (array $media): bool => in_array($media['type'], ['image', 'sticker', 'video'], true));

            if ($showsPicture || in_array($message['context']['kind'] ?? null, ['story_reply', 'story_mention', 'post_share', 'reel_share'], true)) {
                return true;
            }
        }

        return false;
    }

    private function alreadyAsked(ChatConversation $conversation, string $tag): bool
    {
        return collect($conversation->currentMessages())->contains(fn (array $message): bool => ($message['assistantTag'] ?? null) === $tag);
    }

    /**
     * The buyer's messages since the shop last wrote.
     *
     * @return list<array{author: string|null, fromShop: bool, text: string, time: string|null, mid?: string, at?: string, attachment?: string, sentBy?: string, byAssistant?: bool, media?: list<array{id: string, type: string, path: string|null, mime: string|null}>, context?: array<string, mixed>, comment?: bool, productIds?: list<int>, matchedBy?: string, assistantTag?: string}>
     */
    private function latestBuyerMessages(ChatConversation $conversation): array
    {
        $messages = [];

        foreach (array_reverse($conversation->currentMessages()) as $message) {
            if ($message['fromShop']) {
                break;
            }

            $messages[] = $message;
        }

        return $messages;
    }

    /**
     * The buyer's messages since the shop last wrote: that is what is being answered.
     */
    private function latestBuyerText(ChatConversation $conversation): string
    {
        $texts = [];

        foreach (array_reverse($conversation->currentMessages()) as $message) {
            if ($message['fromShop']) {
                break;
            }

            $texts[] = $message['text'];
        }

        return mb_strtolower(implode("\n", $texts));
    }

    /**
     * Whether a buyer's message asks to be answered by a person. A message that only mentions people ("how many employees
     * can I add?", "are you a bot or a human?") is left to the assistant, which can still hand over if it reads it as a request.
     */
    public static function asksForPerson(string $text): bool
    {
        // "Like a human" is about how something writes; "a cake for 15 people" is about guests.
        $text = (string) preg_replace(['/ადამიანივით|adamianivit/u', '/'.self::HOW_MANY.'[ -]*(?:ადამიან|adamian|human|человек)\p{L}*/u'], ' ', mb_strtolower($text));
        $has = fn (string $words): bool => preg_match('/(?<!\p{L})(?:'.$words.')/u', $text) === 1;

        if (preg_match('/(?<!\p{L})(?:(?:talk|speak) to someone|ვინმეს (?:და)?ვ?ე?ლაპარაკ|ვინმესთან (?:საუბ|ლაპარაკ)|vinmes (?:da)?ve?laparak|vinmestan (?:saub|laparak))/u', $text) === 1) {
            return true;
        }

        $who = $has(self::WHO_ANSWERS);

        if (! $who && ! $has(self::STAFF)) {
            return false;
        }

        // Verbs of talking carry prefixes in Georgian and Latin letters ("ველაპარაკო", "დალაპარაკება"), so they match anywhere.
        if (preg_match('/'.self::CONTACT.'/u', $text) === 1 || ($who && $has(self::WANT))) {
            return true;
        }

        // Nothing but the word itself: "operator", "ადამიანი?", "manager please".
        $rest = (string) preg_replace(['/(?<!\p{L})(?:'.self::WHO_ANSWERS.'|'.self::STAFF.')\p{L}*/u', '/(?<!\p{L})(?:გთხოვთ|please|pls|plz)(?!\p{L})/u'], ' ', $text);

        return preg_match('/\p{L}/u', $rest) !== 1;
    }

    /**
     * Whether a text talks about reaching a person, however it is put: for checking that an owner's first message tells
     * buyers how. A buyer's own message is read with asksForPerson().
     */
    public static function mentionsPerson(string $text): bool
    {
        $text = mb_strtolower($text);

        foreach (self::PERSON_WORDS as $word) {
            if (preg_match('/(?<!\p{L})'.preg_quote($word, '/').'/u', $text) === 1) {
                return true;
            }
        }

        return false;
    }
}
