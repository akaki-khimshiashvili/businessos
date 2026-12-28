<?php

namespace App\Services\Leads;

use App\Enums\ChatStatus;
use App\Enums\CustomerStage;
use App\Enums\LeadLevel;
use App\Enums\LeadSignal;
use App\Enums\LeadStage;
use App\Enums\ShopType;
use App\Events\ChatUpdated;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\StockRequest;
use App\Notifications\LeadNotification;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Keeps how likely each buyer of an online shop is to order, as they write, are answered, go silent and order.
 *
 * A lead is one time someone came to buy: an order ends it, and so does a week of silence once they write again (config
 * businessos.leads). The level goes up and down by itself and is copied to the customer, where every screen reads it.
 * A level the team set stays until the next lead. Silence cools a lead only while the shop owes no answer.
 */
class ShopLeads
{
    private const REPLIES_THAT_COUNT = 3;

    public function __construct(private LeadRanker $ranker, private SignalReader $reader, private OrderRhythm $rhythm) {}

    /**
     * A buyer's new message (or comment), after its chat was saved.
     *
     * @param  bool  $notify  Tell the team when this makes them hot; not when the AI assistant is about to answer: it tells them, or hands the chat over
     * @param  string|null  $reason  What they want, in a few words
     */
    public function message(ChatConversation $conversation, string $text, CarbonInterface $at, bool $comment = false, bool $notify = true, ?string $reason = null): void
    {
        $signals = $this->reader->read($text, ...Shop::query()->findOrFail($conversation->shop_id)->kinds());

        $this->record($conversation, $signals, $at, $comment, isMessage: true, notify: $notify, reason: $signals === [] ? null : $reason);
    }

    /**
     * What the AI assistant understood from the whole chat. It says what it saw, never when: what is already known keeps its time.
     *
     * @param  array{level: LeadLevel, reason: string|null, signals?: list<string>|null}  $lead
     */
    public function fromAssistant(ChatConversation $conversation, array $lead, bool $notify): void
    {
        $signals = isset($lead['signals'])
            ? array_values(array_filter(array_map(LeadSignal::tryFrom(...), $lead['signals']), fn (?LeadSignal $signal): bool => in_array($signal, LeadSignal::readByAssistant(), true)))
            // An answer without the list: the level is all it says.
            : match ($lead['level']) {
                LeadLevel::Hot => [LeadSignal::WantsToOrder],
                LeadLevel::Warm => [LeadSignal::NamedProduct],
                default => [],
            };

        // About an order they already have, a complaint, a greeting: a question about delivery in it is no wish to buy.
        $wantsNothing = $lead['level'] === LeadLevel::None;

        if ($wantsNothing) {
            $signals = array_values(array_filter($signals, fn (LeadSignal $signal): bool => ! $signal->isBuying()));
        }

        $this->record($conversation, $signals, $conversation->last_buyer_message_at ?? now(), false, isMessage: false, notify: $notify, reason: $lead['reason'], readOrder: ! $wantsNothing);
    }

    /**
     * A whole chat at once (imported, pasted, or from before leads were kept). Nobody is told.
     */
    public function readChat(ChatConversation $conversation): void
    {
        foreach ($conversation->currentMessages() as $message) {
            if (! $message['fromShop']) {
                $this->message($conversation, $message['text'], $this->timeOf($message, $conversation), ($message['comment'] ?? false) === true, notify: false);
            }
        }
    }

    /**
     * @param  list<LeadSignal>  $signals
     * @param  bool|null  $readOrder  Whether the order put together from the chat counts; null: once the buyer showed they want something
     */
    private function record(ChatConversation $conversation, array $signals, CarbonInterface $at, bool $comment, bool $isMessage, bool $notify, ?string $reason, ?bool $readOrder = null): void
    {
        if ($conversation->customer_id === null) {
            return;
        }

        $shop = Shop::query()->findOrFail($conversation->shop_id);

        [$changed, $tellHot] = DB::transaction(function () use ($conversation, $signals, $at, $comment, $isMessage, $notify, $reason, $readOrder, $shop): array {
            $customer = Customer::query()->lockForUpdate()->find($conversation->customer_id);

            if ($customer === null || $customer->isBlacklisted()) {
                return [false, false];
            }

            $lead = $this->leadFor($customer, $conversation, $signals, $at, $isMessage, $shop->type());

            if ($lead === null) {
                return [false, false];
            }

            $known = $lead->signals;

            $readOrder ??= array_any([...$signals, ...array_map(LeadSignal::from(...), array_keys($known))], fn (LeadSignal $signal): bool => $signal->isBuying());

            foreach ([...$signals, ...($readOrder ? $this->fromOrder($conversation, $shop->type()) : [])] as $signal) {
                $previous = $known[$signal->value] ?? null;

                // The assistant and the order repeat what is already known; only the buyer's own words renew it. A direct message
                // counts more than an earlier comment, never less.
                if ($previous === null || ($isMessage && in_array($signal, $signals, true))) {
                    $known[$signal->value] = ['at' => $at->toIso8601String(), ...($comment && ($previous === null || ($previous['comment'] ?? false)) ? ['comment' => true] : [])];
                }
            }

            if ($isMessage) {
                $lead->buyer_messages++;
                $lead->last_buyer_at = $lead->last_buyer_at->max($at);
            }

            $lead->chat_conversation_id = $conversation->id;
            $lead->signals = $this->withRecords($known, $customer, $conversation, $lead, $at);
            $this->followAnswers($lead, $conversation);

            $before = $lead->score;
            $this->judge($lead, $shop->type());

            if ($isMessage || $lead->score > $before) {
                $lead->trend = match (true) {
                    ! $lead->exists => null,
                    $lead->score >= $before + 5 => 'up',
                    $lead->score <= $before - 5 => 'down',
                    default => $lead->trend,
                };
                // An older message (an imported chat) counted in full when it was written, whatever is left of it now.
                $lead->message_score = $this->ranker->score($lead->signals, $shop->type(), $lead->last_buyer_at);
                $lead->peak_score = max($lead->peak_score, $lead->message_score);
            }

            $isHot = $lead->level === LeadLevel::Hot && ! $customer->lead_by_person && $lead->hot_told_at === null;

            if ($isHot && $notify) {
                $lead->hot_told_at = now();
            }

            $this->keepTeamsChoice($lead, $customer);
            $lead->save();

            return [$this->copyToCustomer($lead, $customer, $reason), $isHot && $notify];
        });

        if ($changed) {
            ChatUpdated::dispatch($conversation->shop_id, $conversation->id);
        }

        if ($tellHot) {
            Notification::send($shop->recipients(), new LeadNotification($conversation, $reason));
        }
    }

    /**
     * The lead this message belongs to: the current one, or a new one when that ended. After an order, "thanks" starts
     * nothing; asking for something does.
     *
     * @param  list<LeadSignal>  $signals
     */
    private function leadFor(Customer $customer, ChatConversation $conversation, array $signals, CarbonInterface $at, bool $isMessage, ShopType $type): ?Lead
    {
        $startsNewBefore = $at->toImmutable()->subDays($type->leadSetting('new_after_days'));
        $current = Lead::query()->where('customer_id', $customer->id)->where('is_current', true)->first();
        $asksForSomething = array_any($signals, fn (LeadSignal $signal): bool => $signal->isBuying());

        if ($current !== null) {
            $ordered = $current->ordered_at !== null;
            $silent = $current->last_buyer_at->lt($startsNewBefore);

            if (! $ordered && ! $silent) {
                return $current;
            }

            // Only a message starts a lead; one written before the order was part of getting there.
            if (! $isMessage || ($ordered && (! $asksForSomething || $at->lte($current->ordered_at)))) {
                return null;
            }

            $current->update(['is_current' => false]);
        } elseif ($customer->stage === CustomerStage::Customer && ! $asksForSomething) {
            // A past buyer with a question about something else.
            return null;
        }

        // What the team decided was about the earlier request.
        if ($customer->lead_by_person && ($current !== null || $customer->lead_updated_at?->lt($startsNewBefore))) {
            $customer->lead_by_person = false;
        }

        return new Lead(['customer_id' => $customer->id, 'chat_conversation_id' => $conversation->id, 'started_at' => $at, 'last_buyer_at' => $at]);
    }

    /**
     * What the order put together from the chat shows: a product, chosen once its size or color is known (or it has only
     * one), and an address.
     *
     * @return list<LeadSignal>
     */
    private function fromOrder(ChatConversation $conversation, ShopType $type): array
    {
        // Already ordered: what the chat put together then says nothing about what they want next.
        if (Lead::query()->where('customer_id', $conversation->customer_id)->where('ordered_at', '>=', $conversation->request_started_at ?? $conversation->created_at)->exists()) {
            return [];
        }

        $items = collect($conversation->extracted['items'] ?? [])->filter(fn (array $item): bool => ($item['productId'] ?? null) !== null);
        $chosen = $items->contains(fn (array $item): bool => ($item['size'] ?? null) !== null || ($item['color'] ?? null) !== null
            || (! $type->sellsByFit() && ProductVariant::query()->where('product_id', $item['productId'])->count() <= 1));

        return array_values(array_filter([
            $chosen ? LeadSignal::ChoseProduct : ($items->isNotEmpty() ? LeadSignal::NamedProduct : null),
            ($conversation->extracted['address'] ?? null) !== null ? LeadSignal::GaveAddress : null,
        ]));
    }

    /**
     * Adds what the shop's own records say: earlier orders, the ad they came from, a sold-out size.
     *
     * @param  array<string, array{at: string, comment?: bool}>  $signals
     * @return array<string, array{at: string, comment?: bool}>
     */
    private function withRecords(array $signals, Customer $customer, ChatConversation $conversation, Lead $lead, CarbonInterface $at): array
    {
        $soldOut = StockRequest::query()->where('chat_conversation_id', $conversation->id)->whereNull('restocked_at')->where('created_at', '>=', $lead->started_at->copy()->subMinute())->exists();
        $isBuyer = $customer->stage === CustomerStage::Customer;

        $facts = [
            LeadSignal::BoughtBefore->value => $isBuyer,
            LeadSignal::DueToOrder->value => $isBuyer && ! isset($signals[LeadSignal::DueToOrder->value]) && $this->rhythm->isDue($customer->id),
            LeadSignal::FromAd->value => $conversation->ad_started_at !== null && $conversation->ad_started_at->gte($lead->started_at->copy()->subMinute()),
            LeadSignal::SizeUnavailable->value => $soldOut,
        ];

        foreach (array_keys(array_filter($facts)) as $value) {
            $signals[$value] ??= ['at' => $at->toIso8601String()];
        }

        if (! $soldOut) {
            unset($signals[LeadSignal::SizeUnavailable->value]);
        }

        if ($lead->buyer_messages >= self::REPLIES_THAT_COUNT) {
            $signals[LeadSignal::KeepsReplying->value] = ['at' => $lead->last_buyer_at->toIso8601String()];
        }

        return $signals;
    }

    /**
     * The chat changed (someone answered, or finished it): whether the buyer still waits for the shop.
     */
    public function chatChanged(ChatConversation $conversation): void
    {
        if ($conversation->customer_id === null) {
            return;
        }

        DB::transaction(function () use ($conversation): void {
            // The same lock as everywhere a lead changes.
            Customer::withoutGlobalScope(ShopScope::class)->lockForUpdate()->find($conversation->customer_id);
            $lead = Lead::withoutGlobalScope(ShopScope::class)->open()->where('chat_conversation_id', $conversation->id)->first();

            if ($lead !== null) {
                $this->followAnswers($lead, $conversation);
                $lead->save();
            }
        });
    }

    /**
     * Notes since when the buyer waits. Once answered, what they showed is moved later by the time they waited: the shop's
     * silence is not theirs.
     */
    private function followAnswers(Lead $lead, ChatConversation $conversation): void
    {
        $since = $this->waitingSince($conversation);

        if ($since === null && $lead->waiting_since !== null) {
            $answer = collect($conversation->messages)->last(fn (array $message): bool => $message['fromShop']);
            $answeredAt = $answer !== null ? $this->timeOf($answer, $conversation) : CarbonImmutable::now();
            $seconds = (int) max(0, $answeredAt->getTimestamp() - $lead->waiting_since->getTimestamp());

            $lead->signals = array_map(function (array $seen) use ($seconds, $answeredAt): array {
                $at = CarbonImmutable::parse($seen['at']);

                return $at->gt($answeredAt) ? $seen : [...$seen, 'at' => $at->addSeconds($seconds)->toIso8601String()];
            }, $lead->signals);
            $lead->longest_wait = max($lead->longest_wait, intdiv($seconds, 60));
        }

        $lead->waiting_since = $since !== null ? Carbon::instance($since) : null;
    }

    /**
     * The first direct message nobody answered; null when the shop had the last word, the chat is finished, or the buyer
     * only said thanks.
     */
    private function waitingSince(ChatConversation $conversation): ?CarbonImmutable
    {
        if ($conversation->status === ChatStatus::Done) {
            return null;
        }

        $since = null;

        foreach (array_reverse($conversation->currentMessages()) as $message) {
            if ($message['fromShop']) {
                break;
            }

            if (($message['comment'] ?? false) !== true && ! $this->reader->isClosing($message['text'])) {
                $since = $this->timeOf($message, $conversation);
            }
        }

        return $since;
    }

    /**
     * An order was saved for this buyer, from the chat or any other way: their lead got there.
     */
    public function ordered(Order $order): void
    {
        $lead = $order->customer_id === null ? null : Lead::withoutGlobalScope(ShopScope::class)->open()->where('customer_id', $order->customer_id)->first();

        if ($lead !== null && ($order->created_at ?? now())->gte($lead->started_at)) {
            $lead->update(['ordered_at' => $order->created_at ?? now(), 'order_id' => $order->id, 'stage' => LeadStage::Ordered, 'waiting_since' => null]);
        }
    }

    /**
     * The team says how interested the buyer is.
     */
    public function setByPerson(Customer $customer, LeadLevel $level): void
    {
        Lead::query()->open()->where('customer_id', $customer->id)->first()?->update(['level' => $level, 'trend' => null]);
    }

    /**
     * Judges a lead again as time passes (hourly, see RefreshLeads).
     */
    public function refresh(Lead $lead, ShopType $type): void
    {
        DB::transaction(function () use ($lead, $type): void {
            $customer = Customer::query()->lockForUpdate()->find($lead->customer_id);
            $lead->refresh();

            if ($customer === null || $lead->ordered_at !== null || ! $lead->is_current) {
                return;
            }

            // Never answered, and the chat is deleted by now: they are not waiting any more.
            $giveUp = now()->subDays((int) config('businessos.legal.retention.chat_days'));

            if ($lead->waiting_since !== null && $lead->waiting_since->lt($giveUp)) {
                $lead->longest_wait = max($lead->longest_wait, (int) $lead->waiting_since->diffInMinutes(now()));
                $lead->waiting_since = null;
            }

            $this->judge($lead, $type);

            if ($lead->score <= $lead->message_score - 5) {
                $lead->trend = 'down';
            }

            $this->keepTeamsChoice($lead, $customer);
            $lead->save();
            $this->copyToCustomer($lead, $customer, null);
        });
    }

    private function judge(Lead $lead, ShopType $type): void
    {
        $lead->score = $this->ranker->score($lead->signals, $type, $lead->waiting_since ?? now());
        $lead->peak_score = max($lead->peak_score, $lead->score);
        $lead->level = $this->ranker->level($lead->score);
        $lead->stage = $this->ranker->stage($lead->signals);
        $lead->dropped = $this->ranker->dropped($lead->signals);
    }

    private function keepTeamsChoice(Lead $lead, Customer $customer): void
    {
        if ($customer->lead_by_person && $customer->lead_level !== null) {
            $lead->level = $customer->lead_level;
            $lead->trend = null;
        }
    }

    /**
     * Returns whether anything a screen shows about them changed.
     */
    private function copyToCustomer(Lead $lead, Customer $customer, ?string $reason): bool
    {
        if (! $customer->lead_by_person) {
            $reason = trim((string) preg_replace('/\s+/u', ' ', (string) $reason));
            $customer->lead_level = $lead->level;
            $customer->lead_reason = $reason !== '' ? mb_substr($reason, 0, 200) : $customer->lead_reason;

            if ($customer->isDirty(['lead_level', 'lead_reason'])) {
                $customer->lead_updated_at = now();
            }
        }

        $changed = $customer->isDirty();
        $customer->save();

        return $changed;
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function timeOf(array $message, ChatConversation $conversation): CarbonImmutable
    {
        return isset($message['at']) ? CarbonImmutable::parse($message['at'])->setTimezone(config('app.timezone')) : ($conversation->last_message_at ?? now())->toImmutable();
    }
}
