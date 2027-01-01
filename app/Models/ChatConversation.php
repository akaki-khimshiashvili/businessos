<?php

namespace App\Models;

use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\ConsentAnswer;
use App\Enums\HandoffReason;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\ShopScope;
use App\Observers\ChatConversationObserver;
use App\Services\Assistant\ChatConsentGate;
use App\Services\Channels\MetaMessageId;
use App\Services\Chat\BuyerEnglish;
use App\Services\Orders\OrderConfirmationMessage;
use Database\Factories\ChatConversationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * A buyer chat with what the analyzer understood from it.
 *
 * Two kinds: pasted (one paste = one chat) and imported from a connected Facebook Page or Instagram account.
 * An imported chat is the real thread: one per buyer per account, kept going over time. When the buyer
 * writes again after it was handled, it reopens as a new request starting at `request_from`; the messages
 * before that are history.
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $customer_id
 * @property int|null $created_by
 * @property int|null $channel_connection_id
 * @property string|null $external_thread_id The buyer's id on the connected account
 * @property OrderChannel $channel
 * @property ChatStatus $status
 * @property string $handler Who answers an imported chat now: "ai" (the assistant, when the shop turned it on) or "person"
 * @property HandoffReason|null $handoff_reason Why it went to a person; null when nobody asked for one
 * @property Carbon|null $handoff_at
 * @property int|null $claimed_by Who from the team is answering it (see ChatClaims); ask isClaimed(), as a claim lapses
 * @property Carbon|null $claimed_at When they took it or last wrote in it
 * @property int $ai_replies Answers the assistant sent in the current chat session
 * @property bool $review_cleared The owner checked this long AI chat and let the assistant carry on ("Looks fine")
 * @property Carbon|null $ai_blocked_at The owner blocked this buyer from AI replies: only people answer them
 * @property int|null $ai_blocked_by
 * @property Carbon|null $ai_resumed_at When someone from the team handed the chat back to the assistant ("Let AI answer")
 * @property string|null $ai_session_summary What the current request was about when the assistant took it over from a person (written by Claude; cleared when a new request starts)
 * @property ConsentAnswer|null $ai_consent A clinic's patient: whether the AI may read their messages; null when they never answered (see ChatConsentGate)
 * @property Carbon|null $ai_consent_at
 * @property string|null $ai_consent_version Version of the question they answered
 * @property ChatIntent $intent Main topic (the inbox tab)
 * @property list<string> $tags Other topics the chat also touches
 * @property int $confidence 0–100
 * @property string $analyzer Which analyzer produced this ("simulated" until a real AI is connected)
 * @property string|null $buyer_name
 * @property string $language Language the buyer writes in: ka or en
 * @property string $transcript The pasted text, as is
 * @property list<array{author: string|null, fromShop: bool, text: string, time: string|null, mid?: string, at?: string, attachment?: string, sentBy?: string, byAssistant?: bool, media?: list<array{id: string, type: string, path: string|null, mime: string|null}>, context?: array<string, mixed>, comment?: bool, productIds?: list<int>, matchedBy?: string, seen?: string, seenItems?: list<array{description: string, productId: int|null}>, assistantTag?: string, sentPhotos?: list<string>, consent?: string, consentAndMore?: bool}> $messages
 * @property int $request_from Index of the first message of the current request
 * @property Carbon|null $request_started_at
 * @property Carbon|null $last_message_at
 * @property Carbon|null $last_buyer_message_at Last direct message from the buyer (opens Meta's 24-hour window)
 * @property string|null $ad_external_id The Meta ad the buyer tapped to start writing
 * @property Carbon|null $ad_started_at When they wrote from it (opens a 7-day window, see dmWindowOpen)
 * @property array{id: string, at: string}|null $pending_comment The buyer's latest unanswered comment (a private reply is allowed for 7 days)
 * @property array{phone: string|null, city: string|null, address: string|null, items: list<array{productId: int|null, name: string, size: string|null, color: string|null, quantity: int}>, delivery?: 'courier'|'pickup'|null, payment?: string|null, source?: 'assistant'} $extracted What the buyer wants (delivery: by courier or collected in person; payment: a PaymentType value the buyer chose); source "assistant" when the AI assistant read it from the whole chat
 * @property Carbon|null $words_deleted_at When the messages of this quiet chat were deleted (see eraseWords); null once someone writes again
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Customer|null $customer
 * @property-read Order|null $order
 * @property-read ChannelConnection|null $channelConnection
 */
#[ObservedBy(ChatConversationObserver::class)]
#[Fillable([
    'shop_id', 'customer_id', 'created_by', 'channel_connection_id', 'external_thread_id', 'channel', 'status', 'handler', 'handoff_reason', 'handoff_at', 'ai_replies', 'review_cleared', 'ai_blocked_at', 'ai_blocked_by', 'ai_resumed_at', 'ai_session_summary', 'ai_consent', 'ai_consent_at', 'ai_consent_version', 'intent', 'tags', 'confidence',
    'analyzer', 'buyer_name', 'language', 'transcript', 'messages', 'request_from', 'request_started_at', 'last_message_at', 'last_buyer_message_at', 'pending_comment', 'extracted',
])]
class ChatConversation extends Model
{
    /** @use HasFactory<ChatConversationFactory> */
    use BelongsToShop, HasFactory;

    use Prunable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => OrderChannel::class,
            'status' => ChatStatus::class,
            'handoff_reason' => HandoffReason::class,
            'handoff_at' => 'datetime',
            'ai_replies' => 'integer',
            'review_cleared' => 'boolean',
            'ai_blocked_at' => 'datetime',
            'claimed_at' => 'datetime',
            'ai_resumed_at' => 'datetime',
            'ai_consent' => ConsentAnswer::class,
            'ai_consent_at' => 'datetime',
            'intent' => ChatIntent::class,
            'tags' => 'array',
            'confidence' => 'integer',
            'messages' => 'array',
            'request_from' => 'integer',
            'request_started_at' => 'datetime',
            'last_message_at' => 'datetime',
            'last_buyer_message_at' => 'datetime',
            'words_deleted_at' => 'datetime',
            'ad_started_at' => 'datetime',
            'pending_comment' => 'array',
            'extracted' => 'array',
        ];
    }

    /**
     * Every chat has an activity time to sort by; a pasted chat's is when it was pasted.
     */
    protected static function booted(): void
    {
        static::creating(function (ChatConversation $conversation): void {
            $conversation->last_message_at ??= $conversation->created_at ?? now();
            $conversation->request_started_at ??= $conversation->last_message_at;
        });

        // The buyer (or the team) writes again: the chat is back in the inbox.
        static::saving(function (ChatConversation $conversation): void {
            if ($conversation->words_deleted_at !== null && $conversation->messages !== []) {
                $conversation->words_deleted_at = null;
            }

            // A finished chat is nobody's, however it was finished (also by an order made from it).
            if ($conversation->status === ChatStatus::Done && $conversation->claimed_by !== null) {
                $conversation->unclaim();
            }
        });
    }

    public const HANDLER_AI = 'ai';

    public const HANDLER_PERSON = 'person';

    /**
     * Same as the column default, so a chat that was just created knows it too.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['handler' => self::HANDLER_AI, 'ai_replies' => 0, 'review_cleared' => false];

    /**
     * The inbox pile the chat is in:
     *
     * - done: handled;
     * - blocked: the owner blocked the buyer from AI replies; people answer whenever they like;
     * - person: the assistant passed it to a person ("Needs a person");
     * - review: the assistant is answering, but the chat has gone on long ("Might need help");
     * - ai: the assistant is answering it (only imported chats, only while the shop has it turned on);
     * - otherwise by topic: orders, questions, returns.
     */
    public function section(bool $aiEnabled): string
    {
        return match (true) {
            $this->status === ChatStatus::Done => 'done',
            $this->isBlockedFromAi() => 'blocked',
            $this->handoff_reason !== null => 'person',
            $aiEnabled && $this->needsReview() => 'review',
            $aiEnabled && $this->isAnsweredByAi() => 'ai',
            default => $this->intent->section(),
        };
    }

    /**
     * The assistant is answering and has sent more replies in this session than a normal chat needs: the owner may want
     * to look (a buyer going in circles, or wasting the shop's AI replies). Hidden again once the owner says "Looks fine".
     */
    public function needsReview(): bool
    {
        return $this->isAnsweredByAi() && ! $this->review_cleared && $this->ai_replies > self::reviewAfterReplies();
    }

    public static function reviewAfterReplies(): int
    {
        return (int) config('businessos.assistant.review_after_replies');
    }

    /**
     * Drops everything worked out from what this person wrote: the topic, the details picked out and the AI's summary.
     */
    public function forgetAnalysis(): void
    {
        $this->intent = ChatIntent::Info;
        $this->tags = [];
        $this->confidence = 0;
        $this->extracted = ['phone' => null, 'city' => null, 'address' => null, 'items' => []];
        $this->ai_session_summary = null;
    }

    /**
     * Whether the patient said yes to the current version of the consent question.
     */
    public function hasAiConsent(): bool
    {
        return $this->ai_consent === ConsentAnswer::Granted && $this->ai_consent_version === ChatConsentGate::version();
    }

    public function isBlockedFromAi(): bool
    {
        return $this->ai_blocked_at !== null;
    }

    /**
     * The owner blocks the buyer from AI replies: the assistant never answers them again (until unblocked), and their
     * chat waits quietly in "Blocked from AI" for a person.
     */
    public function blockFromAi(?User $by): void
    {
        $this->ai_blocked_at = now();
        $this->ai_blocked_by = $by?->id;
        $this->handler = self::HANDLER_PERSON;
    }

    /**
     * A chat from someone on the shop's blacklist is blocked from AI replies too (for a new chat, once the buyer is
     * recognised as that customer).
     */
    public function followCustomerBlacklist(): void
    {
        if ($this->isBlockedFromAi() || $this->customer_id === null || ! $this->isImported()) {
            return;
        }

        $customer = Customer::query()->find($this->customer_id);

        if ($customer?->isBlacklisted() === true) {
            $this->ai_blocked_at = now();
            $this->ai_blocked_by = $customer->blacklisted_by;
            $this->handler = self::HANDLER_PERSON;
        }
    }

    public function unblockFromAi(): void
    {
        $this->ai_blocked_at = null;
        $this->ai_blocked_by = null;
    }

    /**
     * Someone from the team wrote to the buyer (from here or in the Instagram / Messenger app). From now on people answer
     * this chat until it is finished: the assistant must never cut into a conversation a person is having, also when the
     * owner wrote first or wrote into a chat that was already handled (the buyer's answer then reopens it for the team).
     * The exception is a word sent right after confirming the chat's order: the sale is closed, the chat stays where it is.
     */
    public function personWrote(bool $aiEnabled): void
    {
        if (! $this->isImported()) {
            return;
        }

        if ($aiEnabled && $this->isAnsweredByAi() && $this->orderJustConfirmed()) {
            // As if handed back after this message, so the buyer's "thanks" does not count as answering a person.
            $this->ai_resumed_at = now();
            $this->unclaim();

            return;
        }

        // With the assistant on, a chat it had (or a comment left for the team) shows up as taken over. Otherwise the
        // chat simply stays with people, so turning the assistant on later does not hand it a conversation in progress.
        if ($aiEnabled && ! $this->isBlockedFromAi() && ($this->handler === self::HANDLER_AI || $this->handoff_reason === HandoffReason::Comment)) {
            $this->handOff(HandoffReason::TakenOver);

            return;
        }

        $this->handler = self::HANDLER_PERSON;
    }

    /**
     * Someone from the team wrote in this chat within the last few minutes (config businessos.assistant.person_quiet_minutes).
     */
    public function personWroteRecently(): bool
    {
        $since = now()->subMinutes((int) config('businessos.assistant.person_quiet_minutes'));

        // Handed back on purpose: what the team wrote before that does not keep the assistant quiet.
        if ($this->ai_resumed_at !== null && $this->ai_resumed_at->gte($since)) {
            $since = $this->ai_resumed_at->copy()->addSecond();
        }

        foreach (array_reverse($this->messages) as $message) {
            if (! isset($message['at']) || Carbon::parse($message['at'])->lt($since)) {
                return false;
            }

            if ($message['fromShop'] && ($message['byAssistant'] ?? false) !== true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the assistant's next reply takes the chat over from a person: the latest message from the shop (comments
     * under posts aside) was written by someone from the team, not by the assistant.
     */
    public function isAiTakingOver(): bool
    {
        foreach (array_reverse($this->messages) as $message) {
            if (! $message['fromShop'] || ($message['comment'] ?? false) === true || in_array($message['assistantTag'] ?? null, [OrderConfirmationMessage::TAG, ...ChatConsentGate::TAGS], true)) {
                continue;
            }

            return ($message['byAssistant'] ?? false) !== true;
        }

        return false;
    }

    /**
     * Open chats the team has not handled yet: the ones the AI assistant is answering wait for nobody.
     *
     * @param  Builder<ChatConversation>  $query
     */
    public function scopeWaitingForTeam(Builder $query, bool $aiEnabled): void
    {
        $query->where('status', ChatStatus::Open)
            ->when($aiEnabled, fn (Builder $query) => $query->whereNot(fn (Builder $query) => $query
                ->whereNotNull('channel_connection_id')->where('handler', self::HANDLER_AI)->whereNull('handoff_reason')));
    }

    /**
     * The same rules as section(), as a query.
     *
     * @param  Builder<ChatConversation>  $query
     * @param  list<string>  $intents  Topics for the orders / questions / returns piles
     */
    public function scopeInSection(Builder $query, string $section, bool $aiEnabled, array $intents = []): void
    {
        if ($section === 'done') {
            $query->where('status', ChatStatus::Done);

            return;
        }

        $query->where('status', ChatStatus::Open);

        if ($section === 'blocked') {
            $query->whereNotNull('ai_blocked_at');

            return;
        }

        $query->whereNull('ai_blocked_at');

        if ($section === 'person') {
            $query->whereNotNull('handoff_reason');

            return;
        }

        $query->whereNull('handoff_reason');
        $aiAnswered = fn (Builder $query) => $query->whereNotNull('channel_connection_id')->where('handler', self::HANDLER_AI);
        $longChat = fn (Builder $query) => $query->where('review_cleared', false)->where('ai_replies', '>', self::reviewAfterReplies());

        if ($section === 'review' || $section === 'ai') {
            if (! $aiEnabled) {
                $query->whereRaw('1 = 0');

                return;
            }

            $aiAnswered($query);
            $section === 'review' ? $longChat($query) : $query->whereNot($longChat);

            return;
        }

        $query->whereIn('intent', $intents)->when($aiEnabled, fn (Builder $query) => $query->whereNot($aiAnswered));
    }

    /**
     * Imported, and the assistant (not a person) is in charge of it.
     */
    public function isAnsweredByAi(): bool
    {
        return $this->isImported() && $this->handler === self::HANDLER_AI && $this->handoff_reason === null && ! $this->isBlockedFromAi();
    }

    /**
     * The language the app's own lines to the buyer (the assistant's introduction, handover notes) are written in:
     * Georgian or English only. Text in any other alphabet (Cyrillic and the like) gets English, and so does anything
     * that is not Georgian script when the shop is outside Georgia; otherwise the chat's language.
     */
    public function buyerLocale(): string
    {
        $latest = collect($this->currentMessages())->reverse()->first(fn (array $message): bool => ! $message['fromShop'] && trim($message['text']) !== '');
        $text = $latest['text'] ?? '';

        if (preg_match('/\p{Cyrillic}/u', $text) === 1 || BuyerEnglish::isWrittenIn($this->currentMessages())) {
            return 'en';
        }

        if (preg_match('/\p{Georgian}/u', $text) !== 1 && $this->loadMissing('shop')->shop?->isGeorgian() === false) {
            return 'en';
        }

        return $this->language;
    }

    /**
     * The language of the assistant's own fixed lines (introduction, handover notes, holding message): Russian when the
     * buyer's latest words are in Cyrillic, otherwise buyerLocale() (ka or en). Georgian typed in Latin letters stays Georgian.
     */
    public function assistantLocale(): string
    {
        $latest = collect($this->currentMessages())->reverse()->first(fn (array $message): bool => ! $message['fromShop'] && trim($message['text']) !== '');

        return preg_match('/\p{Cyrillic}/u', (string) ($latest['text'] ?? '')) === 1 ? 'ru' : $this->buyerLocale();
    }

    /**
     * Whether the assistant handed this chat to a person for a reason that leaves the buyer waiting for an answer, and
     * nobody from the team has written since (the buyer then gets one short holding message when they write again).
     */
    public function isWaitingForPerson(): bool
    {
        if (! $this->isImported() || $this->isBlockedFromAi() || $this->handler !== self::HANDLER_PERSON || $this->handoff_at === null) {
            return false;
        }

        if (! in_array($this->handoff_reason, [HandoffReason::Requested, HandoffReason::Return, HandoffReason::Unsure, HandoffReason::TooManyMessages, HandoffReason::OrderReady, HandoffReason::NoConsent, HandoffReason::DeleteData], true)) {
            return false;
        }

        foreach ($this->messages as $message) {
            if ($message['fromShop'] && ($message['byAssistant'] ?? false) !== true && isset($message['at']) && Carbon::parse($message['at'])->gte($this->handoff_at)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the assistant answers the buyer's next direct message: it is in charge of the chat, or it handed a finished
     * order to the team and nobody from the team has taken the chat or written since (until then it keeps answering the buyer's questions;
     * the chat stays with "Needs a person" so the order still gets confirmed).
     */
    public function assistantMayAnswer(): bool
    {
        if ($this->isAnsweredByAi()) {
            return true;
        }

        if (! $this->isImported() || $this->isBlockedFromAi() || $this->handler !== self::HANDLER_PERSON || $this->handoff_reason !== HandoffReason::OrderReady || $this->handoff_at === null || $this->isClaimed()) {
            return false;
        }

        foreach ($this->messages as $message) {
            $byTeam = $message['fromShop'] && ($message['byAssistant'] ?? false) !== true;

            if ($byTeam && isset($message['at']) && Carbon::parse($message['at'])->gte($this->handoff_at)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether an order from this chat was confirmed a few minutes ago (config businessos.assistant.after_confirm_minutes).
     */
    private function orderJustConfirmed(): bool
    {
        $minutes = (int) config('businessos.assistant.after_confirm_minutes');

        return $minutes > 0 && $this->exists && Order::query()
            ->where('chat_conversation_id', $this->id)
            ->where('status', '!=', OrderStatus::Cancelled)
            ->whereHas('events', fn (Builder $event) => $event->where('type', 'status_changed')
                ->where('payload->to', OrderStatus::Confirmed->value)
                ->where('created_at', '>=', now()->subMinutes($minutes)))
            ->exists();
    }

    /**
     * A person takes the chat from the assistant. The first reason sticks (a person answering an "asked for a person" chat keeps that reason),
     * except a parked comment, which gives way to whatever happens next.
     */
    public function handOff(HandoffReason $reason): void
    {
        // A comment parked for the team is not a reason that should stick once someone actually steps in.
        if ($this->handoff_reason === HandoffReason::Comment && $reason !== HandoffReason::Comment) {
            $this->handoff_reason = null;
            $this->handoff_at = null;
        }

        $this->handler = self::HANDLER_PERSON;
        $this->handoff_reason ??= $reason;
        $this->handoff_at ??= now();
    }

    /**
     * Whether someone from the team can hand this chat back to the assistant now ("Let AI answer"): an open imported
     * chat that a person has (taken over, handed over, or the team simply wrote in it), not blocked, with the assistant on.
     */
    public function canResumeAi(bool $aiEnabled): bool
    {
        return $aiEnabled && $this->isImported() && $this->status === ChatStatus::Open && ! $this->isBlockedFromAi() && ! $this->isAnsweredByAi()
            // A patient who did not agree is never handed to the assistant by the team, only by their own yes.
            && $this->handoff_reason !== HandoffReason::NoConsent
            && ! in_array($this->ai_consent, [ConsentAnswer::Declined, ConsentAnswer::Withdrawn, ConsentAnswer::Underage], true);
    }

    /**
     * "Let AI answer": the assistant takes the chat back straight away, in the middle of the conversation. The team's
     * earlier messages no longer keep it quiet, its reply limits start again, and the chat is not flagged as long again.
     * Someone from the team writing again takes it back over.
     */
    public function resumeAi(): void
    {
        $this->handBackToAi();
        $this->ai_resumed_at = now();
        $this->review_cleared = true;
    }

    /**
     * Whether the buyer's new message goes back to the assistant: the chat is with the team only because it was imported
     * or taken over, and nobody from the team has written (or taken it) for hours, so the buyer would otherwise wait
     * unanswered. Chats the assistant handed over on purpose (asked for a person, an order to confirm, a return, unsure,
     * a limit reached, a failed reply) and blocked buyers stay with the team.
     */
    public function goesBackToAi(): bool
    {
        $hours = (int) config('businessos.assistant.take_back_after_hours');

        if ($hours < 1 || ! $this->isImported() || $this->isBlockedFromAi() || $this->handler !== self::HANDLER_PERSON
            || ! in_array($this->handoff_reason, [null, HandoffReason::TakenOver], true)) {
            return false;
        }

        $since = now()->subHours($hours);

        if ($this->handoff_at?->gt($since) === true || ($this->claimed_by !== null && $this->claimed_at?->gt($since) === true)) {
            return false;
        }

        foreach ($this->messages as $message) {
            if ($message['fromShop'] && ($message['byAssistant'] ?? false) !== true && isset($message['at']) && Carbon::parse($message['at'])->gt($since)) {
                return false;
            }
        }

        return true;
    }

    /**
     * After "Finished": the next message from this buyer is the assistant's again (a blocked buyer stays with people).
     */
    public function handBackToAi(): void
    {
        $this->handler = $this->isBlockedFromAi() ? self::HANDLER_PERSON : self::HANDLER_AI;
        $this->handoff_reason = null;
        $this->handoff_at = null;
        $this->unclaim();
    }

    /**
     * Whether someone from the team has this chat now: they took it, or wrote in it, within the last hours.
     */
    public function isClaimed(): bool
    {
        return $this->claimed_by !== null && $this->claimed_at?->gt(self::claimsSince()) === true;
    }

    public function isClaimedByOther(int $userId): bool
    {
        return $this->isClaimed() && $this->claimed_by !== $userId;
    }

    public function claimFor(User $user): void
    {
        $this->claimed_by = $user->id;
        $this->claimed_at = now();
    }

    public function unclaim(): void
    {
        $this->claimed_by = null;
        $this->claimed_at = null;
    }

    /**
     * Open chats this person is answering.
     *
     * @param  Builder<ChatConversation>  $query
     */
    public function scopeClaimedBy(Builder $query, int $userId): void
    {
        $query->where('status', ChatStatus::Open)->where('claimed_by', $userId)->where('claimed_at', '>', self::claimsSince());
    }

    private static function claimsSince(): Carbon
    {
        return now()->subHours((int) config('businessos.chats.claim_hours'));
    }

    /** Meta's standard messaging window: replies through the API are allowed this long after the buyer's last message. */
    public const REPLY_WINDOW_HOURS = 24;

    /** A chat started from a click-to-message ad may be answered (also by the assistant) for this long after that first message. */
    public const AD_WINDOW_DAYS = 7;

    /** A comment can be answered with one private message for this long. */
    public const COMMENT_REPLY_DAYS = 7;

    /** After the 24-hour window a person (never the assistant) may still answer for this long, tagged as a human agent reply. */
    public const HUMAN_AGENT_DAYS = 7;

    public function isImported(): bool
    {
        return $this->channel_connection_id !== null;
    }

    /**
     * Whether a reply can be sent from the app right now: the account is connected and the buyer wrote within the window.
     * A person from the team gets Meta's longer human agent window; the assistant only the 24-hour one.
     */
    public function canReplyInApp(bool $byPerson = false): bool
    {
        return $this->channelConnection?->isActive() === true
            && ($this->dmWindowOpen() || ($byPerson && ! $this->isWhatsapp() && $this->humanAgentWindowOpen()) || $this->answerableComment() !== null);
    }

    /**
     * A WhatsApp chat: replies are free, and only possible, within 24 hours of the buyer's last message. Later it would
     * take a paid template message, which the app never sends.
     */
    public function isWhatsapp(): bool
    {
        return $this->channel === OrderChannel::Whatsapp && $this->channel_connection_id !== null;
    }

    /**
     * The buyer wrote a direct message within the last 7 days: a person may answer with Meta's human agent tag.
     */
    public function humanAgentWindowOpen(): bool
    {
        return $this->last_buyer_message_at !== null && $this->last_buyer_message_at->gt(now()->subDays(self::HUMAN_AGENT_DAYS));
    }

    /**
     * The buyer wrote a direct message within Meta's 24-hour window, or started this chat from a click-to-message ad within
     * the last 7 days (Meta: "the window may last up to 7 days from that message").
     */
    public function dmWindowOpen(): bool
    {
        return ($this->last_buyer_message_at !== null && $this->last_buyer_message_at->gt(now()->subHours(self::REPLY_WINDOW_HOURS)))
            || (! $this->isWhatsapp() && $this->ad_started_at !== null && $this->ad_started_at->gt(now()->subDays(self::AD_WINDOW_DAYS)));
    }

    /**
     * The buyer's unanswered comment that can still get a private reply.
     *
     * @return array{id: string, at: string}|null
     */
    public function answerableComment(): ?array
    {
        $comment = $this->pending_comment;

        return $comment !== null && Carbon::parse($comment['at'])->gt(now()->subDays(self::COMMENT_REPLY_DAYS)) ? $comment : null;
    }

    /**
     * The message a reply quotes, wherever it is in the thread; null when it is not a reply or the quoted message is not kept here.
     *
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>|null
     */
    public function quotedBy(array $message): ?array
    {
        $mid = $message['replyTo'] ?? null;

        if (! is_string($mid)) {
            return null;
        }

        return collect($this->messages)->first(fn (array $earlier): bool => MetaMessageId::same($earlier['mid'] ?? null, $mid));
    }

    /**
     * The messages of the current request (an imported thread keeps everything before it as history), without the
     * question whether the AI may be used and the answer to it: they are not part of what the buyer wants (an answer that says more stays).
     *
     * @return list<array{author: string|null, fromShop: bool, text: string, time: string|null, mid?: string, at?: string, attachment?: string, sentBy?: string, byAssistant?: bool, media?: list<array{id: string, type: string, path: string|null, mime: string|null}>, context?: array<string, mixed>, comment?: bool, productIds?: list<int>, matchedBy?: string, assistantTag?: string, sentPhotos?: list<string>}>
     */
    public function currentMessages(): array
    {
        return array_values(array_filter(
            array_slice($this->messages, $this->request_from),
            fn (array $message): bool => (! isset($message['consent']) || ($message['consentAndMore'] ?? false)) && ! in_array($message['assistantTag'] ?? null, ChatConsentGate::TAGS, true),
        ));
    }

    /**
     * Matches the buyer's name or handle, words in the chat, or the phone found in it.
     * Phone search ignores spaces and the +995 prefix, like the customer search.
     *
     * @param  Builder<ChatConversation>  $query
     */
    public function scopeSearch(Builder $query, ?string $term): void
    {
        $term = trim((string) $term);

        if ($term === '') {
            return;
        }

        $like = '%'.addcslashes(mb_strtolower(ltrim($term, '@')), '%_\\').'%';
        $digits = preg_replace('/\D+/', '', $term) ?? '';

        if (str_starts_with($digits, '995') && strlen($digits) > 3) {
            $digits = substr($digits, 3);
        }

        $query->where(function (Builder $query) use ($like, $digits): void {
            $query->whereRaw('lower(buyer_name) like ?', [$like])
                ->orWhereRaw('lower(transcript) like ?', [$like])
                ->orWhereHas('customer', fn (Builder $customer) => $customer->whereRaw('lower(name) like ?', [$like]));

            if (strlen($digits) >= 3) {
                $query->orWhere('extracted->phone', 'like', '%'.$digits.'%');
            }
        });
    }

    /**
     * Who from the team took it last; only meaningful while isClaimed().
     *
     * @return BelongsTo<User, $this>
     */
    public function claimer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claimed_by');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The latest order made from this chat, if any (an imported thread can lead to several over time).
     *
     * @return HasOne<Order, $this>
     */
    public function order(): HasOne
    {
        return $this->hasOne(Order::class)->latestOfMany();
    }

    /**
     * The order made for what the buyer is asking now. An order from an earlier request does not count: a returning
     * buyer can order again in the same chat.
     */
    public function currentOrder(): ?Order
    {
        $order = $this->order;

        if ($order === null || ($this->request_started_at !== null && $order->created_at->lt($this->request_started_at->copy()->startOfMinute()))) {
            return null;
        }

        return $order;
    }

    /**
     * @return BelongsTo<ChannelConnection, $this>
     */
    public function channelConnection(): BelongsTo
    {
        return $this->belongsTo(ChannelConnection::class, 'channel_connection_id');
    }

    /**
     * Chats that still have their messages: the only ones people see.
     *
     * @param  Builder<ChatConversation>  $query
     */
    public function scopeWithWords(Builder $query): void
    {
        $query->whereNull('words_deleted_at');
    }

    /**
     * Deletes everything said and sent in a quiet chat (config businessos.legal.retention.chat_days) and closes it. The
     * empty row stays for the statistics, the AI block and reminders. Saved quietly: this is not the chat changing.
     */
    public function eraseWords(): void
    {
        $this->pruning();

        $products = array_filter($this->extracted['items'] ?? [], fn (array $item): bool => ($item['productId'] ?? null) !== null);

        $this->messages = [];
        $this->transcript = '';
        $this->ai_session_summary = null;
        $this->pending_comment = null;
        // Which catalog products were asked about is kept for the product statistics.
        $this->extracted = ['phone' => null, 'city' => null, 'address' => null, 'items' => array_values($products)];
        $this->request_from = 0;
        $this->status = ChatStatus::Done;
        $this->handBackToAi();
        $this->words_deleted_at = now();
        $this->timestamps = false;
        $this->saveQuietly();
        $this->timestamps = true;
    }

    /**
     * The empty row of a chat whose messages were deleted long ago (config businessos.legal.retention.chat_months). Runs without a shop context, so the shop scope is lifted.
     *
     * @return Builder<ChatConversation>
     */
    public function prunable(): Builder
    {
        return static::withoutGlobalScope(ShopScope::class)->where('last_message_at', '<', now()->subMonths((int) config('businessos.legal.retention.chat_months')));
    }

    /**
     * Deletes the chat's photos, videos and voice messages before the chat itself.
     */
    protected function pruning(): void
    {
        $this->deleteMedia();
    }

    public function deleteMedia(): void
    {
        $paths = collect($this->messages)->pluck('media')->flatten(1)->pluck('path')->filter()->all();

        if ($paths !== []) {
            Storage::disk(config('filesystems.default'))->delete($paths);
        }
    }
}
