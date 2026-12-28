<?php

namespace App\Services\Chat;

use App\Enums\LeadLevel;
use App\Events\ChatUpdated;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Shop;
use App\Notifications\LeadNotification;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Leads\ShopLeads;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Decides how interested a person who wrote in is: a hot lead (ready to buy or book), a warm one (considering) or nothing.
 *
 * All the rules live here: automatic signals (the AI assistant's reading of the chat, a phone number, clear words when no
 * AI answers) only move a person up, and never touch someone whose level the team set, who already became a customer or
 * who is on the blacklist. The team is told once, when a person becomes hot.
 *
 * Online shops have finer rules of their own: what their buyers show goes to ShopLeads.
 */
class LeadScoring
{
    public const REASON_MAX_CHARS = 200;

    /** Words of someone looking for work: they are not a lead, whatever else the message says. */
    private const JOB_WORDS = '/ვაკანსი|სამსახურ|დასაქმ|vakansi|samsax|dasaqm|\b(job|jobs|vacancy|vacancies|hiring|cv|resume)\b|ваканси|работ[ауеы]|резюме/iu';

    /** Clear intent to buy or book. */
    private const HOT_WORDS = '/(?<!არ )(?<!არ)(ვიყიდი|შევუკვეთავ|დავჯავშნი|ჩამწერეთ|ჩაწერა მინდა|მინდა ჩაწერა|შეკვეთა მინდა|მინდა შეკვეთა|ყიდვა მინდა|მინდა ყიდვა|დაჯავშნა მინდა|მინდა დაჯავშნა)'
        .'|(?<!ar )\b(viyidi|shevukvetav|davjavshni|chamweret|chaweret|chawera minda|minda chawera|shekveta minda|minda shekveta|yidva minda|minda yidva|avigeb)\b'
        .'|(?<!not )\b(i(\'|’)?ll take (it|one)|i will take (it|one)|i want to (buy|order|book)|i(\'|’)?d like to (buy|order|book)|book me|can i (book|order))\b'
        .'|(?<!не )(хочу (купить|заказать|записаться|забронировать)|запишите меня|забронируйте|оформите заказ)/iu';

    /** Questions about price or availability. */
    private const WARM_WORDS = '/რა ღირს|რამდენი ღირს|ფასი|ფასები|ფასდაკლება|მარაგში|გაქვთ'
        .'|\b(ra girs|ra ghirs|ramdeni girs|ramdeni ghirs|fasi|fasebi|fasdakleba|gaqvt|gakvt)\b'
        .'|\b(how much|price|prices|in stock|available|availability|do you have|discount)\b'
        .'|сколько стоит|цена|цены|в наличии|есть ли|скидк/iu';

    public function __construct(private ShopLeads $shopLeads) {}

    /**
     * How interested the AI assistant found the person, from the whole chat.
     *
     * @param  array{level: LeadLevel, reason: string|null, signals?: list<string>|null}  $lead
     */
    public function fromAssistant(ChatConversation $conversation, array $lead, bool $notify = true): void
    {
        if ($conversation->customer_id === null) {
            return;
        }

        if ($this->isShop($conversation)) {
            $this->shopLeads->fromAssistant($conversation, $lead, $notify);

            return;
        }

        $this->signal($conversation->customer_id, $lead['level'], $lead['reason'], $conversation, $notify);
    }

    /**
     * An automatic signal about the person. Raises their level, or refreshes the reason at the same level.
     *
     * @param  bool  $notify  Tell the team when this makes them hot (not when the same decision hands the chat over)
     */
    public function signal(int $customerId, LeadLevel $level, ?string $reason, ChatConversation $conversation, bool $notify = true): void
    {
        if ($level === LeadLevel::None) {
            return;
        }

        $reason = $this->cleanReason($reason);

        [$changed, $becameHot] = DB::transaction(function () use ($customerId, $level, $reason): array {
            $customer = Customer::query()->lockForUpdate()->find($customerId);

            if ($customer === null || $customer->lead_by_person || ! $customer->isLead() || $customer->isBlacklisted()) {
                return [false, false];
            }

            $current = $customer->lead_level ?? LeadLevel::None;

            if ($level->rank() < $current->rank() || ($level === $current && ($reason === null || $reason === $customer->lead_reason))) {
                return [false, false];
            }

            $customer->forceFill(['lead_level' => $level, 'lead_reason' => $reason, 'lead_updated_at' => now()])->save();

            return [true, $level === LeadLevel::Hot && $current !== LeadLevel::Hot];
        });

        if (! $changed) {
            return;
        }

        ChatUpdated::dispatch($conversation->shop_id, $conversation->id);

        if ($becameHot && $notify) {
            Notification::send(Shop::query()->findOrFail($conversation->shop_id)->recipients(), new LeadNotification($conversation, $reason));
        }
    }

    /**
     * Someone from the team says how interested the person is. Automatic signals do not change it afterwards.
     */
    public function setByPerson(Customer $customer, LeadLevel $level): void
    {
        $customer->forceFill([
            'lead_level' => $level,
            'lead_reason' => $level === LeadLevel::None ? null : $customer->lead_reason,
            'lead_by_person' => true,
            'lead_updated_at' => now(),
        ])->save();

        $this->shopLeads->setByPerson($customer, $level);

        $customer->conversations()->pluck('id')->each(fn (int $id) => ChatUpdated::dispatch($customer->shop_id, $id));
    }

    /**
     * A buyer's new direct message: a phone number makes them hot. When no AI is going to read the chat, clear words about
     * buying, booking, prices or availability count too. An online shop's buyers are judged by ShopLeads, comments too.
     */
    public function fromBuyerMessage(ChatConversation $conversation, string $text, bool $aiAnswers, ?CarbonInterface $sentAt = null, bool $isComment = false): void
    {
        if ($this->isShop($conversation)) {
            $this->shopLeads->message($conversation, $text, $sentAt ?? now(), $isComment, notify: ! $aiAnswers, reason: $aiAnswers ? null : $this->excerpt($text));

            return;
        }

        if ($isComment || $conversation->customer_id === null || trim($text) === '' || preg_match(self::JOB_WORDS, $text) === 1) {
            return;
        }

        $level = match (true) {
            $this->hasPhoneNumber($text) => LeadLevel::Hot,
            $aiAnswers => null,
            preg_match(self::HOT_WORDS, $text) === 1 => LeadLevel::Hot,
            preg_match(self::WARM_WORDS, $text) === 1 => LeadLevel::Warm,
            default => null,
        };

        if ($level !== null) {
            $this->signal($conversation->customer_id, $level, $this->excerpt($text), $conversation);
        }
    }

    private function isShop(ChatConversation $conversation): bool
    {
        return Shop::query()->findOrFail($conversation->shop_id)->isShop();
    }

    private function hasPhoneNumber(string $text): bool
    {
        preg_match_all('/(?<![\d])\+?\d[\d\s\-().]{7,18}\d(?!\d)/u', $text, $matches);

        foreach ($matches[0] as $candidate) {
            if (PhoneNormalizer::normalizeMobile($candidate) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The buyer's own words as the reason, for signals no AI described.
     */
    private function excerpt(string $text): string
    {
        return mb_strimwidth(trim(preg_replace('/\s+/u', ' ', $text) ?? ''), 0, 80, '…');
    }

    private function cleanReason(?string $reason): ?string
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', (string) $reason));

        return $reason === '' ? null : mb_substr($reason, 0, self::REASON_MAX_CHARS);
    }
}
