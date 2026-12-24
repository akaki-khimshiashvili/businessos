<?php

namespace App\Services\Assistant;

use App\Enums\ConsentAnswer;
use App\Enums\HandoffReason;
use App\Events\ChatUpdated;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Shop;
use App\Services\Channels\ChannelReplySender;
use App\Services\Channels\MetaApiException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A clinic's patient has to agree before the AI assistant reads their chat: what they write can reveal their health.
 *
 * The app asks with a fixed message (no AI involved), reads the yes or no itself, and remembers it on the chat, so a
 * patient is asked once. The question and its answer are left out of what the assistant reads
 * (ChatConversation::currentMessages), so after a yes it simply answers what the patient first wrote.
 * Shops, appointments businesses and AI responders are not asked.
 */
class ChatConsentGate
{
    /** Tags of the app's own messages about consent. */
    public const ASK_TAG = 'consent_ask_adult';

    /** The question from before it said "18+": still ours, but a yes to it is not a yes to the present one. */
    private const OLD_ASK_TAG = 'consent_ask';

    public const NOTE_TAG = 'consent_note';

    public const TAGS = [self::ASK_TAG, self::OLD_ASK_TAG, self::NOTE_TAG];

    /** Asked this many times in one request, a patient who writes about something else goes to a person. */
    private const MAX_ASKS = 2;

    /** Someone still writing when the question arrives gets this many seconds to see it before being asked again. */
    private const SECONDS_TO_READ = 15;

    private const URGENT = '/ვერ ვსუნთქ|სუნთქვა მიჭირს|მიჭირს სუნთქვა|ვიხრჩობ|ვიგუდები|გულმკერდ\p{L}* (?:\p{L}+ )?(?:ტკივ|მტკივ)|(?:ტკივ|მტკივ)\p{L}* (?:\p{L}+ )?(?:გული|გულმკერდ)|გული (?:\p{L}+ )?მტკივა|გონება\p{L}* (?:\p{L}+ )?(?:დავკარგ|დაკარგ)|სისხლდენა|სისხლი არ (?:\p{L}+ )?ჩერდება|ver vsuntqav|sisxldena|guli mtkiva|can.?t breathe|cannot breathe|trouble breathing|chest pain|heavy bleeding|bleeding (?:won.?t|does ?n.?t) stop|passed out|suicid|не могу дышать|трудно дышать|боль в груди|кровотечени|потерял\p{L}* сознание/iu';

    /** The Georgian ones by sound (ConsentWords::sounds), for messages in Latin letters. */
    private const URGENT_SOUNDS = '/(?<![a-z])ver vsuntk|suntkva (?:[a-z]+ )?mi[cv]irs|mi[cv]irs suntkva|vixr[cv]ob|vigudebi|gulmkerd[a-z]* (?:[a-z]+ )?m?tkiv|tkiv[a-z]* (?:[a-z]+ )?(?:guli|gulmkerd)|(?<![a-z])guli (?:[a-z]+ )?mtkiva|goneba[a-z]* (?:[a-z]+ )?(?:davkarg|dakarg|vkarg)|sisxldena|sisxli ar (?:[a-z]+ )?cerdeba/';

    public function __construct(private ChannelReplySender $sender, private ConsentRecords $records) {}

    public static function version(): string
    {
        return (string) config('businessos.assistant.consent_version');
    }

    public function appliesTo(?Shop $shop): bool
    {
        return $shop?->isClinic() === true;
    }

    /**
     * Whether AI may be used on this chat at all (answers, suggestions).
     */
    public function allows(?Shop $shop, ChatConversation $conversation): bool
    {
        return ! $this->appliesTo($shop) || $conversation->hasAiConsent();
    }

    /**
     * Reads what the patient wrote for an answer and remembers it: a yes or no to the question, a yes after all while
     * the chat waits for a person, consent taken back at any time, or that they are under 18.
     */
    public function readAnswer(ChatConversation $conversation, Shop $shop): void
    {
        if (! $this->appliesTo($shop)) {
            return;
        }

        $changed = DB::transaction(function () use ($conversation, $shop): bool {
            $fresh = ChatConversation::query()->lockForUpdate()->findOrFail($conversation->id);
            [$index, $answer] = $this->latestAnswer($fresh);

            if ($answer === null) {
                return false;
            }

            $messages = $fresh->messages;
            $question = collect(array_slice($messages, 0, $index))->last(fn (array $message): bool => ($message['assistantTag'] ?? null) === self::ASK_TAG);

            // Said no long ago, was told they can still agree, and now does: the question they were asked is on the record.
            if ($question === null && $answer === ConsentAnswer::Granted) {
                $question = $this->records->questionAsked($fresh);
            }

            $messages[$index]['consent'] = $answer->value;

            // "I agree, how much is it?": the rest of the message is for the assistant.
            if ($answer === ConsentAnswer::Granted && ConsentWords::agreesAndSaysMore($messages[$index]['text'])) {
                $messages[$index]['consentAndMore'] = true;
            }

            $fresh->messages = $messages;
            $fresh->ai_consent = $answer;
            $fresh->ai_consent_at = now();
            $fresh->ai_consent_version = self::version();

            if ($answer === ConsentAnswer::Granted) {
                $this->bringBackQuestion($fresh, $index);

                if ($fresh->handoff_reason === HandoffReason::NoConsent) {
                    $fresh->handBackToAi();
                }
            } else {
                $this->forget($fresh);
            }

            $fresh->save();

            $this->records->keep($fresh, $shop, $answer, $question, $messages[$index]);

            return true;
        });

        if ($changed) {
            $conversation->refresh()->load('channelConnection');
            ChatUpdated::dispatch($conversation->shop_id, $conversation->id);
        }
    }

    /**
     * Without the patient's yes: asks for it, or says a person will answer. Returns why the
     * chat now goes to a person, or null while the question waits for an answer.
     *
     * @throws MetaApiException
     */
    public function askOrPass(ChatConversation $conversation, Shop $shop): ?HandoffReason
    {
        $locale = PatientLanguage::of($conversation);

        if (self::isUrgent($this->unansweredText($conversation))) {
            $this->say($conversation, __('If this is urgent, please call 112 right away. Our team has your message and will reply soon.', [], $locale), self::NOTE_TAG);

            return HandoffReason::Unsure;
        }

        if ($conversation->ai_consent === ConsentAnswer::Underage) {
            $this->say($conversation, __('Of course! A person from our team will answer you. The AI assistant will not use your messages.', [], $locale), self::NOTE_TAG);

            return HandoffReason::NoConsent;
        }

        if ($conversation->ai_consent !== null && $conversation->ai_consent !== ConsentAnswer::Granted) {
            $this->say($conversation, __('Of course! The AI assistant will not use your messages, a person from our team will answer you. If you change your mind, write “I agree”.', [], $locale), self::NOTE_TAG);

            return HandoffReason::NoConsent;
        }

        // Asked for a person before we could even ask: no need to.
        if (RuleBasedChatAssistant::asksForPerson($this->unansweredText($conversation))) {
            $this->say($conversation, __('Of course! I have passed the chat to our team, a person will answer you soon.', [], $locale), self::NOTE_TAG);

            return HandoffReason::Requested;
        }

        // Several messages handled at the same moment: one of them asks.
        if (! Cache::add('consent-ask:'.$conversation->id, true, 3)) {
            return null;
        }

        // Counted from the last answer: someone whose record the owner deleted is asked from the start.
        $messages = array_slice($conversation->messages, $conversation->request_from);
        $answered = collect($messages)->filter(fn (array $message): bool => isset($message['consent']))->keys()->last();
        $asked = collect($messages)
            ->slice($answered === null ? 0 : $answered + 1)
            ->filter(fn (array $message): bool => ($message['assistantTag'] ?? null) === self::ASK_TAG)
            ->count();

        if ($asked >= self::MAX_ASKS) {
            $this->say($conversation, __('I have passed the chat to our team, a person will answer you soon.', [], $locale), self::NOTE_TAG);

            return HandoffReason::NoConsent;
        }

        $text = $asked === 0
            ? self::question($shop, $locale)
            : __('Write “I agree” if you are 18+ (or the child’s parent) and agree to the AI assistant using your data, including health information, to help you. To talk to a person, write “operator”. Details: :link', ['link' => self::pageUrl($shop, $locale)], $locale);

        $this->say($conversation, $text, self::ASK_TAG, [__('Yes, I agree', [], $locale), __('Talk to a person', [], $locale)]);

        return null;
    }

    /**
     * Seconds to wait before reacting to a message that is no answer: longer when the question went out only just now
     * (they were probably still typing). An emergency never waits.
     */
    public function pause(ChatConversation $conversation, Shop $shop): int
    {
        if ($this->allows($shop, $conversation) || $conversation->ai_consent !== null) {
            return 0;
        }

        $text = $this->unansweredText($conversation);
        $question = collect($conversation->messages)->last(fn (array $message): bool => $message['fromShop']);

        if (($question['assistantTag'] ?? null) !== self::ASK_TAG || ! isset($question['at']) || self::isUrgent($text) || ConsentWords::asksToDeleteData($text)) {
            return 0;
        }

        return max(0, self::SECONDS_TO_READ - (int) Carbon::parse($question['at'])->diffInSeconds(now()));
    }

    /**
     * The patient asks for their data to be deleted: told that a person will see to it, whatever they answered about the
     * AI (which never reads this). Returns whether the chat now goes to a person for it.
     *
     * @throws MetaApiException
     */
    public function passDeletionRequest(ChatConversation $conversation, Shop $shop): bool
    {
        if (! $this->appliesTo($shop) || $conversation->handoff_reason === HandoffReason::DeleteData || ! ConsentWords::asksToDeleteData($this->unansweredText($conversation))) {
            return false;
        }

        $this->say($conversation, __('I have passed your request to delete your data to our team. A person will take care of it and write to you here.', [], PatientLanguage::of($conversation)), self::NOTE_TAG);

        return true;
    }

    /**
     * After a yes with nothing left to answer (the team or a holding note answered meanwhile): asks what they need.
     * Returns whether it did.
     *
     * @throws MetaApiException
     */
    public function askWhatTheyNeed(ChatConversation $conversation, Shop $shop): bool
    {
        $messages = $conversation->currentMessages();

        if (! $this->appliesTo($shop) || ($messages !== [] && ! $messages[array_key_last($messages)]['fromShop'])) {
            return false;
        }

        $this->say($conversation, __('Thank you! How can I help you?', [], PatientLanguage::of($conversation)), self::NOTE_TAG);

        return true;
    }

    /**
     * The first message every patient gets. A clinic cannot edit it, only ask BusinessOS for another greeting (FirstMessage).
     */
    public static function question(Shop $shop, string $locale): string
    {
        return FirstMessage::text($shop, $locale);
    }

    /**
     * The short page behind the link. The key keeps clinics from being listed by counting up the number.
     */
    public static function pageUrl(Shop $shop, string $locale): string
    {
        return route('legal.ai-chat', ['shop' => $shop->id, 'key' => self::pageKey($shop->id), 'lang' => $locale]);
    }

    public static function pageKey(int $shopId): string
    {
        return substr(hash_hmac('sha256', 'ai-chat-page:'.$shopId, (string) config('app.key')), 0, 10);
    }

    /**
     * The newest message from the patient that is an answer and was not read before.
     *
     * @return array{0: int, 1: ConsentAnswer|null}
     */
    private function latestAnswer(ChatConversation $conversation): array
    {
        $found = [0, null];
        $afterQuestion = false;
        $byPerson = false;
        $answered = false;
        $consent = $conversation->ai_consent;

        foreach ($conversation->messages as $index => $message) {
            if (($message['comment'] ?? false) === true) {
                continue;
            }

            if ($message['fromShop']) {
                $afterQuestion = ($message['assistantTag'] ?? null) === self::ASK_TAG;
                $answered = $answered && ! $afterQuestion;
                $byPerson = ($message['byAssistant'] ?? false) !== true;

                continue;
            }

            // Already read: only what came after it can change the answer.
            if (isset($message['consent'])) {
                $found = [0, null];
                $consent = ConsentAnswer::tryFrom($message['consent']);
                $answered = $consent !== null;

                continue;
            }

            // A minor cannot agree for themselves, whatever they write next: only deleting the record starts over.
            if ($consent === ConsentAnswer::Underage) {
                continue;
            }

            if (ConsentWords::saysUnderage($message['text'], $afterQuestion)) {
                $found = [$index, ConsentAnswer::Underage];
                $consent = ConsentAnswer::Underage;

                continue;
            }

            $answer = ConsentWords::withdraws($message['text']) && $consent === ConsentAnswer::Granted
                ? ConsentAnswer::Withdrawn
                : ConsentWords::read($message['text'], $afterQuestion);

            // "I agree" said to someone from the team is about whatever they were discussing. Agreeing needs our question.
            if ($answer === ConsentAnswer::Granted && ! $afterQuestion && ($byPerson || ! $this->wasAskedBefore($conversation, $index) || $consent === ConsentAnswer::Granted)) {
                continue;
            }

            // "Yes", "yes" sent twice to the same question is one answer.
            if ($answered && $answer === $consent) {
                continue;
            }

            if ($answer !== null) {
                $found = [$index, $answer];
                $consent = $answer;
            }
        }

        return $found;
    }

    /**
     * After a no: what was worked out about this person automatically goes too. What the team set by hand stays.
     */
    private function forget(ChatConversation $conversation): void
    {
        $conversation->forgetAnalysis();
        $customer = $conversation->customer_id !== null ? Customer::query()->find($conversation->customer_id) : null;

        if ($customer !== null && ! $customer->lead_by_person && $customer->lead_level !== null) {
            $customer->forceFill(['lead_level' => null, 'lead_reason' => null, 'lead_updated_at' => null])->save();
        }
    }

    private function wasAskedBefore(ChatConversation $conversation, int $index): bool
    {
        return collect(array_slice($conversation->messages, 0, $index))->contains(fn (array $message): bool => ($message['assistantTag'] ?? null) === self::ASK_TAG)
            || $this->records->questionAsked($conversation) !== null;
    }

    /**
     * A yes that came hours later opened a new request of its own: the question asked before it belongs to it too.
     */
    private function bringBackQuestion(ChatConversation $conversation, int $answerIndex): void
    {
        $from = $answerIndex;

        for ($index = $answerIndex - 1; $index >= 0; $index--) {
            $message = $conversation->messages[$index];

            if ($message['fromShop'] && ! in_array($message['assistantTag'] ?? null, self::TAGS, true)) {
                break;
            }

            $from = $index;
        }

        $conversation->request_from = min($conversation->request_from, $from);
    }

    private static function isUrgent(string $text): bool
    {
        return preg_match(self::URGENT, $text) === 1 || preg_match(self::URGENT_SOUNDS, ConsentWords::sounds($text)) === 1;
    }

    /**
     * What the patient wrote since anyone last answered them.
     */
    private function unansweredText(ChatConversation $conversation): string
    {
        $texts = [];

        foreach (array_reverse($conversation->messages) as $message) {
            if ($message['fromShop']) {
                break;
            }

            $texts[] = $message['text'];
        }

        return implode("\n", array_reverse($texts));
    }

    /**
     * @param  list<string>  $buttons
     *
     * @throws MetaApiException
     */
    private function say(ChatConversation $conversation, string $text, string $tag, array $buttons = []): void
    {
        $this->sender->send($conversation, $text, sender: null, byAssistant: true, assistantTag: $tag, buttons: $buttons);
        $conversation->refresh()->load('channelConnection');
    }
}
