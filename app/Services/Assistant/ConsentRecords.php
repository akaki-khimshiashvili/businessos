<?php

namespace App\Services\Assistant;

use App\Enums\AppointmentStatus;
use App\Enums\ChatStatus;
use App\Enums\ConsentAnswer;
use App\Enums\HandoffReason;
use App\Enums\OrderChannel;
use App\Models\Appointment;
use App\Models\AssistantQuestion;
use App\Models\BookingChat;
use App\Models\ChatConsent;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\ServiceRecord;
use App\Models\Shop;
use App\Services\Channels\ChannelMessageIngestor;
use App\Services\Legal\LegalDocuments;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A clinic's patients (everyone who wrote or booked) and the records of what each answered about the AI assistant.
 *
 * Records outlive the chat they came from, and a patient who writes again later is known by them. Only the clinic's
 * owner deletes them.
 */
class ConsentRecords
{
    /** What a message's "consent" becomes when its record is deleted: still not part of what the AI reads, but no answer. */
    private const FORGOTTEN = 'forgotten';

    public function __construct(private LegalDocuments $documents) {}

    /**
     * @param  array<string, mixed>|null  $question  The message they answered
     * @param  array<string, mixed>  $reply
     */
    public function keep(ChatConversation $conversation, Shop $shop, ConsentAnswer $answer, ?array $question, array $reply): ChatConsent
    {
        $customer = $conversation->customer_id !== null ? Customer::query()->find($conversation->customer_id) : null;

        return ChatConsent::query()->create([
            'shop_id' => $conversation->shop_id,
            'chat_conversation_id' => $conversation->id,
            'customer_id' => $conversation->customer_id,
            'answer' => $answer,
            'reply' => trim($reply['text']),
            'question' => $question['text'] ?? null,
            'version' => ChatConsentGate::version(),
            'channel' => $conversation->channel->value,
            'account_id' => $conversation->external_thread_id,
            'contact_name' => $customer !== null ? mb_substr($customer->name, 0, 160) : null,
            'contact_account' => $conversation->buyer_name,
            'contact_phone' => $customer->phone ?? ($conversation->channel === OrderChannel::Whatsapp ? '+'.ltrim((string) $conversation->external_thread_id, '+') : null),
            'clinic_name' => mb_substr($shop->name, 0, 160),
            'clinic_account' => $conversation->channelConnection !== null ? mb_substr($conversation->channelConnection->name, 0, 160) : null,
            'asked_at' => $this->moment($question),
            'replied_at' => $this->moment($reply) ?? now(),
            'question_mid' => $question['mid'] ?? null,
            'reply_mid' => $reply['mid'] ?? null,
            'page_html' => $question !== null ? $this->page($shop, preg_match('/lang=(ka|en|ru)\b/', $question['text'], $match) === 1 ? $match[1] : 'en')['html'] : null,
        ]);
    }

    /**
     * The question (its current version) this person answered before, once the chat itself no longer has it.
     *
     * @return array{text: string, at: string|null, mid: string|null}|null
     */
    public function questionAsked(ChatConversation $conversation): ?array
    {
        $record = $this->of($conversation)->first(fn (ChatConsent $record): bool => $record->question !== null && $record->version === ChatConsentGate::version());

        return $record !== null ? ['text' => $record->question, 'at' => $record->asked_at?->toIso8601String(), 'mid' => $record->question_mid] : null;
    }

    /**
     * The page behind the link in the question.
     *
     * @return array{title: string, html: string}
     */
    public function page(Shop $shop, string $locale): array
    {
        return $this->documents->render('ai-chat', $locale, [
            'clinic' => $shop->name,
            'clinic_contact' => implode(', ', array_filter([$shop->phone, $shop->address, $shop->city])) ?: $shop->name,
        ]);
    }

    /**
     * A new chat (not saved yet) with someone whose earlier chat is gone: their last answer still stands.
     */
    public function restore(ChatConversation $conversation): void
    {
        $latest = ChatConsent::query()
            ->where('channel', $conversation->channel->value)
            ->where('account_id', $conversation->external_thread_id)
            ->latest('id')
            ->first();

        if ($latest !== null) {
            $conversation->forceFill(['ai_consent' => $latest->answer, 'ai_consent_at' => $latest->replied_at ?? $latest->created_at, 'ai_consent_version' => $latest->version]);
        }
    }

    /**
     * The records left behind by this person's earlier chat belong to their new one.
     */
    public function adopt(ChatConversation $conversation): void
    {
        $inUse = ChatConversation::query()->whereNotNull('channel_connection_id')->select('id');

        ChatConsent::query()
            ->where('channel', $conversation->channel->value)
            ->where('account_id', $conversation->external_thread_id)
            ->where(fn (EloquentBuilder $query) => $query->whereNull('chat_conversation_id')->orWhereNotIn('chat_conversation_id', $inUse))
            ->update(['chat_conversation_id' => $conversation->id]);
    }

    /**
     * The clinic's patients, one row each. "p" is a contact: everyone with a visit or a chat, their chats collapsed into
     * the one row (which shows the answer of the latest chat). "c" is a chat with no contact, "r" a person whose chat is
     * gone but whose record is kept.
     */
    public function people(): Builder
    {
        $noVisit = 'null::timestamp as next_at, null::bigint as next_doctor, null::timestamp as last_at, null::bigint as last_doctor, 0 as no_shows, null::date as record_on, null::bigint as record_doctor';

        $chats = ChatConversation::query()
            ->leftJoin('customers', 'customers.id', '=', 'chat_conversations.customer_id')
            ->where(fn (EloquentBuilder $query) => $query
                ->whereNotNull('channel_connection_id')
                ->orWhereIn('chat_conversations.id', ChatConsent::query()->whereNotNull('chat_conversation_id')->select('chat_conversation_id')))
            ->selectRaw("'c' as source, chat_conversations.id as id, customers.id as customer_id, coalesce(customers.name, chat_conversations.buyer_name) as name, chat_conversations.buyer_name as account, customers.phone as phone,
                chat_conversations.channel as channel, chat_conversations.ai_consent as answer, chat_conversations.ai_consent_version as version, chat_conversations.ai_consent_at as answered_at,
                coalesce(chat_conversations.last_message_at, chat_conversations.created_at) as wrote_at,
                coalesce(chat_conversations.handoff_reason = ? and chat_conversations.status = ?, false) as wants_deletion, {$noVisit}", [HandoffReason::DeleteData->value, ChatStatus::Open->value]);

        $gone = ChatConsent::query()
            ->leftJoin('customers', 'customers.id', '=', 'chat_consents.customer_id')
            ->whereNull('chat_conversation_id')
            ->whereNotExists(fn (Builder $newer) => $newer->from('chat_consents as newer')
                ->whereColumn('newer.shop_id', 'chat_consents.shop_id')
                ->whereColumn('newer.channel', 'chat_consents.channel')
                ->whereColumn('newer.account_id', 'chat_consents.account_id')
                ->whereColumn('newer.id', '>', 'chat_consents.id'))
            ->selectRaw("'r' as source, chat_consents.id as id, customers.id as customer_id, coalesce(customers.name, chat_consents.contact_name, chat_consents.contact_account) as name, chat_consents.contact_account as account,
                coalesce(customers.phone, chat_consents.contact_phone) as phone, chat_consents.channel as channel, chat_consents.answer as answer, chat_consents.version as version,
                coalesce(chat_consents.replied_at, chat_consents.created_at) as answered_at, coalesce(chat_consents.replied_at, chat_consents.created_at) as wrote_at, false as wants_deletion, {$noVisit}");

        $booked = Customer::query()
            ->joinSub($this->visitsByCustomer(), 'visits', 'visits.customer_id', '=', 'customers.id')
            ->selectRaw("'v' as source, customers.id as id, customers.id as customer_id, customers.name as name, null::varchar as account, customers.phone as phone,
                null::varchar as channel, null::varchar as answer, null::varchar as version, null::timestamp as answered_at, visits.booked_at as wrote_at, false as wants_deletion,
                visits.next_at, visits.next_doctor, visits.last_at, visits.last_doctor, visits.no_shows, null::date as record_on, null::bigint as record_doctor");

        // Someone whose visits were all deleted for being old is still a patient: what they had done is kept.
        $served = Customer::query()
            ->joinSub(ServiceRecord::query()->groupBy('customer_id')->selectRaw('customer_id, max(date) as record_on, (array_agg(doctor_id order by date desc, id desc))[1] as record_doctor'), 'records', 'records.customer_id', '=', 'customers.id')
            ->selectRaw("'h' as source, customers.id as id, customers.id as customer_id, customers.name as name, null::varchar as account, customers.phone as phone,
                null::varchar as channel, null::varchar as answer, null::varchar as version, null::timestamp as answered_at, records.record_on::timestamp as wrote_at, false as wants_deletion,
                null::timestamp as next_at, null::bigint as next_doctor, null::timestamp as last_at, null::bigint as last_doctor, 0 as no_shows, records.record_on, records.record_doctor");

        // A record whose chat is gone joins its contact only when that contact is listed for something else.
        $marked = DB::query()
            ->fromSub($chats->toBase()->unionAll($gone->toBase())->unionAll($booked->toBase())->unionAll($served->toBase()), 'entries')
            ->selectRaw("entries.*, case when customer_id is not null and bool_or(source <> 'r') over (partition by customer_id) then 'p' || customer_id else source || id end as person");

        // The first row of a person is their latest chat, else their record, else only their visits.
        $ranked = DB::query()->fromSub($marked, 'marked')->selectRaw("marked.*,
            row_number() over (partition by person order by (source in ('v', 'h')), (source = 'r'), wrote_at desc, id desc) as position,
            max(wrote_at) over (partition by person) as active_at,
            bool_or(wants_deletion) over (partition by person) as any_deletion,
            string_agg(account, ' ') over (partition by person) as accounts,
            max(next_at) over (partition by person) as person_next_at,
            max(next_doctor) over (partition by person) as person_next_doctor,
            max(last_at) over (partition by person) as person_last_at,
            max(last_doctor) over (partition by person) as person_last_doctor,
            max(no_shows) over (partition by person) as person_no_shows,
            max(record_on) over (partition by person) as person_record_on,
            max(record_doctor) over (partition by person) as person_record_doctor");

        $people = DB::query()->fromSub($ranked, 'ranked')->where('position', 1)->selectRaw("case when person like 'p%' then 'p' else source end as kind,
            case when person like 'p%' then customer_id else id end as id, name, phone, channel, answer, version, answered_at, source not in ('v', 'h') as has_words,
            active_at, any_deletion as wants_deletion, accounts, person_next_at as next_at, person_next_doctor as next_doctor, person_last_at as last_at,
            person_last_doctor as last_doctor, person_no_shows as no_shows,
            person_record_on as record_on, person_record_doctor as record_doctor");

        return DB::query()->fromSub($people, 'people');
    }

    /**
     * Each contact's visits in one line: when one was last booked, the next one, the last one and how often they did not come.
     *
     * @return EloquentBuilder<Appointment>
     */
    private function visitsByCustomer(): EloquentBuilder
    {
        $upcoming = array_map(fn (AppointmentStatus $status): string => $status->value, AppointmentStatus::upcoming());
        $next = 'filter (where status in (?, ?) and starts_at >= ?)';
        $last = 'filter (where status <> ? and starts_at < ?)';
        $coming = [...$upcoming, now()];
        $past = [AppointmentStatus::Cancelled->value, now()];

        return Appointment::query()
            ->whereNotNull('customer_id')
            ->groupBy('customer_id')
            ->selectRaw("customer_id, max(created_at) as booked_at, count(*) filter (where status = ?) as no_shows,
                min(starts_at) {$next} as next_at, (array_agg(doctor_id order by starts_at) {$next})[1] as next_doctor,
                max(starts_at) {$last} as last_at, (array_agg(doctor_id order by starts_at desc) {$last})[1] as last_doctor",
                [AppointmentStatus::NoShow->value, ...$coming, ...$coming, ...$past, ...$past]);
    }

    /**
     * Everything these chats and records (of one person) ever answered, newest first.
     *
     * @return Collection<int, ChatConsent>
     */
    public function of(ChatConversation|ChatConsent ...$people): Collection
    {
        if ($people === []) {
            return new Collection;
        }

        return ChatConsent::query()
            ->where(function (EloquentBuilder $query) use ($people): void {
                foreach ($people as $person) {
                    $account = $person instanceof ChatConversation ? $person->external_thread_id : $person->account_id;
                    $channel = $person instanceof ChatConversation ? $person->channel->value : $person->channel;

                    $query->orWhere($person instanceof ChatConversation ? 'chat_conversation_id' : 'id', $person->id)
                        ->when($account !== null, fn (EloquentBuilder $query) => $query->orWhere(fn (EloquentBuilder $query) => $query->where('channel', $channel)->where('account_id', $account)));
                }
            })
            ->latest('id')
            ->get();
    }

    /**
     * The owner deletes a person's records: the answer goes with its proof, so they are asked again if they write.
     *
     * @param  list<ChatConversation|ChatConsent>  $people  The chats and records of one person
     */
    public function forget(array $people): void
    {
        DB::transaction(function () use ($people): void {
            $records = $this->of(...$people);
            $chatIds = $this->chatIds($records, $people);

            foreach (ChatConversation::query()->whereKey($chatIds)->lockForUpdate()->get() as $chat) {
                $chat->messages = array_map(fn (array $message): array => isset($message['consent']) ? [...$message, 'consent' => self::FORGOTTEN] : $message, $chat->messages);
                $chat->forceFill(['ai_consent' => null, 'ai_consent_at' => null, 'ai_consent_version' => null]);
                $chat->forgetAnalysis();
                $chat->save();
            }

            ChatConsent::query()->whereKey($records->modelKeys())->delete();
        });
    }

    /**
     * The owner deletes everything the chats hold about a person: the messages, the records, the team's notes, what they had done, and the contact unless a
     * booked visit still needs it (visits are the clinic's own records and stay in the calendar).
     *
     * @param  list<ChatConversation|ChatConsent>  $people  The chats and records of one person
     * @param  Customer|null  $contact  Their contact, also when there is no chat or record
     */
    public function erase(array $people, ?Customer $contact = null): void
    {
        $chats = DB::transaction(function () use ($people, $contact): Collection {
            $records = $this->of(...$people);
            $chatIds = $this->chatIds($records, $people);
            $chats = ChatConversation::query()->whereKey($chatIds)->get();
            $customerIds = $records->pluck('customer_id')->merge($chats->pluck('customer_id'))->push($contact?->id)->filter()->unique();

            ServiceRecord::query()->whereIn('customer_id', $customerIds)->delete();
            BookingChat::query()->whereIn('chat_conversation_id', $chatIds)->delete();
            AssistantQuestion::query()->whereIn('chat_conversation_id', $chatIds)->delete();

            foreach ($chats as $chat) {
                ChannelMessageIngestor::rememberCleared($chat);
                $chat->delete();
            }

            ChatConsent::query()->whereKey($records->modelKeys())->delete();

            foreach (Customer::query()->whereKey($customerIds->all())->get() as $customer) {
                $customer->forceFill(['lead_level' => null, 'lead_reason' => null, 'lead_updated_at' => null, 'notes' => null, 'history_erased_at' => now()]);

                if ($customer->conversations()->exists() || $customer->orders()->exists() || Appointment::query()->where('customer_id', $customer->id)->exists()) {
                    $customer->save();
                } else {
                    $customer->delete();
                }
            }

            return $chats;
        });

        $chats->each->deleteMedia();
    }

    /**
     * @param  Collection<int, ChatConsent>  $records
     * @param  list<ChatConversation|ChatConsent>  $people
     * @return list<int>
     */
    private function chatIds(Collection $records, array $people): array
    {
        return $records->pluck('chat_conversation_id')
            ->merge(array_map(fn (ChatConversation|ChatConsent $person): ?int => $person instanceof ChatConversation ? $person->id : null, $people))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>|null  $message
     */
    private function moment(?array $message): ?Carbon
    {
        return isset($message['at']) ? Carbon::parse($message['at'])->setTimezone(config('app.timezone')) : null;
    }
}
