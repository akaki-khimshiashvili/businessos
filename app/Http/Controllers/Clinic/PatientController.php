<?php

namespace App\Http\Controllers\Clinic;

use App\Enums\AppointmentStatus;
use App\Enums\ChatStatus;
use App\Enums\ConsentAnswer;
use App\Enums\HandoffReason;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\ChatConsent;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Doctor;
use App\Models\ServiceRecord;
use App\Models\Shop;
use App\Services\Assistant\ChatConsentGate;
use App\Services\Assistant\ConsentRecords;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Booking\AppointmentService;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\ServiceHistory;
use App\Services\Chat\ChatPresenter;
use App\Support\ShopTime;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A clinic's patients: everyone who wrote or booked, with their visits, chats, the team's notes, what each answered
 * about the AI assistant and the record that proves it. The team reads them; only the owner deletes.
 *
 * A person is addressed as "p12" (their contact), "c12" (a chat with no contact) or "r5" (a record whose chat is gone).
 * A "c" or "r" address of someone with a contact shows the contact's whole page.
 */
class PatientController extends Controller
{
    private const PER_PAGE = 30;

    private const PAST_VISITS = 50;

    private const EARLIER_SERVICES = 200;

    private const FILTERS = ['coming', 'granted', 'declined', 'none'];

    public function __construct(private ConsentRecords $records, private ChatPresenter $presenter, private CurrentShop $currentShop, private AppointmentService $appointments, private ServiceHistory $services) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ChatConversation::class);

        $filter = in_array($request->query('answer'), self::FILTERS, true) ? $request->query('answer') : null;
        $search = mb_substr(trim($request->string('q')->toString()), 0, 100);

        $people = $this->filtered($filter)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
                $digits = preg_replace('/\D+/', '', $search) ?? '';

                $query->where(fn (Builder $query) => $query
                    ->whereRaw('lower(name) like ?', [$like])
                    ->orWhereRaw('lower(accounts) like ?', [$like])
                    ->when(strlen($digits) >= 3, fn (Builder $query) => $query->orWhere('phone', 'like', '%'.$digits.'%')));
            })
            // Someone waiting for their data to be deleted comes first.
            ->orderByDesc('wants_deletion')
            ->orderByDesc('active_at')
            ->orderBy('kind')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $doctors = Doctor::query()
            ->whereKey($people->getCollection()->flatMap(fn (object $person): array => [$person->next_doctor, $person->last_doctor, $person->record_doctor])->filter()->unique()->values()->all())
            ->pluck('name', 'id');
        $shop = $this->currentShop->get();
        $visit = fn (?string $at, ?int $doctorId): ?array => $at !== null ? $this->moment($shop, Carbon::parse($at), $doctors->get($doctorId)) : null;

        $people->through(function (object $person) use ($visit, $doctors): array {
            $answer = $person->answer !== null ? ConsentAnswer::from($person->answer) : null;
            $next = $visit($person->next_at, $person->next_doctor);

            return [
                'key' => $person->kind.$person->id,
                'name' => $person->name,
                'phone' => PhoneNormalizer::format($person->phone),
                'channel' => $person->channel,
                'wantsDeletion' => (bool) $person->wants_deletion,
                'consent' => $person->has_words ? $this->presenter->consentAnswer($answer, $person->version, $person->answered_at !== null ? Carbon::parse($person->answered_at) : null) : null,
                'next' => $next,
                'last' => match (true) {
                    $next !== null => null,
                    $person->last_at !== null => $visit($person->last_at, $person->last_doctor),
                    // Of a deleted visit only the day is known.
                    $person->record_on !== null => ['date' => $person->record_on, 'time' => null, 'doctorName' => $doctors->get($person->record_doctor)],
                    default => null,
                },
                'noShows' => (int) $person->no_shows,
            ];
        });

        return Inertia::render('Patients/Index', [
            'people' => Inertia::scroll($people),
            'filters' => ['answer' => $filter, 'q' => $search],
            'counts' => [
                'all' => $this->filtered(null)->count(),
                ...collect(self::FILTERS)->mapWithKeys(fn (string $filter): array => [$filter => $this->filtered($filter)->count()])->all(),
            ],
        ]);
    }

    public function show(Request $request, string $person): Response
    {
        ['customer' => $customer, 'chats' => $chats, 'records' => $records] = $this->find($person);

        $shop = $this->currentShop->get();
        $chat = $chats->first();
        $latest = $records->first();
        $open = $chats->first(fn (ChatConversation $chat): bool => $chat->words_deleted_at === null);
        $account = $chat?->buyer_name ?? $latest?->contact_account;
        $phone = $customer?->phone ?? $latest?->contact_phone;
        $canBook = $request->user()->can('create', Appointment::class);
        $query = $customer !== null ? $this->appointments->patientQuery($customer->id, $customer->phone) : null;
        $money = $request->user()->can('viewFinancials', $shop);

        return Inertia::render('Patients/Show', [
            'person' => [
                'key' => $person,
                'name' => $customer?->name ?? $latest?->contact_name ?? $chat?->buyer_name ?? $latest?->contact_account,
                'account' => $account,
                'phone' => PhoneNormalizer::format($phone),
                'tel' => $phone !== null ? 'tel:'.$phone : null,
                'channel' => $chat?->channel->value ?? $latest?->channel,
                'consent' => match (true) {
                    $chat !== null => $this->presenter->consent($chat),
                    $latest !== null => $this->presenter->consentAnswer($latest->answer, $latest->version, $latest->replied_at ?? $latest->created_at),
                    default => null,
                },
                'wantsDeletion' => $chats->contains(fn (ChatConversation $chat): bool => $chat->status === ChatStatus::Open && $chat->handoff_reason === HandoffReason::DeleteData),
                // A chat whose messages were deleted for being old has nothing to open.
                'chatUrl' => $open !== null ? route('inbox.show', $open->id) : null,
                'newVisitUrl' => $canBook && ($customer !== null || $open !== null)
                    ? route('calendar.index', array_filter(['new' => 1, 'customer' => $customer?->id, 'chat' => $open?->id]))
                    : null,
            ],
            'visits' => $query !== null ? $this->visits($shop, $query, $money, $customer) : null,
            'notes' => $customer !== null ? ['text' => $customer->notes] : null,
            'chats' => $chats->map(fn (ChatConversation $chat): array => [
                'id' => $chat->id,
                'channel' => $chat->channel->value,
                'at' => ShopTime::local($chat->last_message_at ?? $chat->created_at)->locale(app()->getLocale())->translatedFormat('j M Y, H:i'),
                'open' => $chat->status === ChatStatus::Open,
                'url' => $chat->words_deleted_at === null ? route('inbox.show', $chat->id) : null,
            ])->all(),
            'records' => $records->map(fn (ChatConsent $record): array => [
                'id' => $record->id,
                'answer' => $record->answer->value,
                'label' => __($record->answer->label()),
                'question' => $record->question,
                'askedAt' => $this->time($record->asked_at),
                'reply' => $record->reply,
                'repliedAt' => $this->time($record->replied_at ?? $record->created_at),
                'savedAt' => $this->time($record->created_at),
                'name' => $record->contact_name,
                'account' => $record->contact_account,
                'accountId' => $record->account_id,
                'phone' => $record->contact_phone,
                'channel' => $record->channel,
                'clinicName' => $record->clinic_name,
                'clinicAccount' => $record->clinic_account,
                'messageIds' => array_values(array_filter([$record->question_mid, $record->reply_mid])),
                'version' => $record->version,
                'pageHtml' => $record->page_html,
            ])->all(),
            'canDelete' => $this->currentShop->isOwner(),
            // Without a chat, record, note or earlier service there is nothing to delete for someone the calendar still needs.
            'canDeleteAll' => $chats->isNotEmpty() || $records->isNotEmpty() || $customer?->notes !== null
                || ($customer !== null && ServiceRecord::query()->where('customer_id', $customer->id)->exists()) || ($customer !== null && ! Appointment::query()->where('customer_id', $customer->id)->exists()),
        ]);
    }

    /**
     * What the team keeps about a patient for itself.
     */
    public function notes(Request $request, string $person): RedirectResponse
    {
        $customer = $this->find($person)['customer'];
        abort_if($customer === null, 404);

        $customer->update(['notes' => $request->validate(['notes' => ['nullable', 'string', 'max:2000']])['notes'] ?? null]);
        Inertia::flash('success', __('Note saved.'));

        return back();
    }

    /**
     * Deletes the records of what this person answered. They are asked again if they write.
     */
    public function destroyRecords(string $person): RedirectResponse
    {
        abort_unless($this->currentShop->isOwner(), 403);

        ['chats' => $chats, 'records' => $records] = $this->find($person);
        $this->records->forget([...$chats->all(), ...$records->all()]);
        Inertia::flash('success', __('Record deleted.'));

        $stays = match ($person[0]) {
            'p' => true,
            'c' => ChatConversation::query()->whereKey($this->id($person))->whereNotNull('channel_connection_id')->exists(),
            default => false,
        };

        return $stays ? redirect()->route('patients.show', $person) : redirect()->route('patients.index');
    }

    /**
     * Deletes the person's chats, records and contact.
     */
    public function destroy(string $person): RedirectResponse
    {
        abort_unless($this->currentShop->isOwner(), 403);

        ['customer' => $customer, 'chats' => $chats, 'records' => $records] = $this->find($person);
        $this->records->erase([...$chats->all(), ...$records->all()], $customer);
        Inertia::flash('success', __('The patient’s data was deleted.'));

        // Only a contact the calendar still needs is left to look at.
        return $person[0] === 'p' && Customer::query()->whereKey($this->id($person))->exists()
            ? redirect()->route('patients.show', $person)
            : redirect()->route('patients.index');
    }

    /**
     * The person behind an address: their contact if they have one, their chats (latest first) and records (newest first).
     *
     * @return array{customer: Customer|null, chats: Collection<int, ChatConversation>, records: Collection<int, ChatConsent>}
     */
    private function find(string $person): array
    {
        Gate::authorize('viewAny', ChatConversation::class);
        $id = $this->id($person);
        $chat = $person[0] === 'c' ? ChatConversation::query()->findOrFail($id) : null;
        $record = $person[0] === 'r' ? ChatConsent::query()->findOrFail($id) : null;

        $customer = match ($person[0]) {
            'p' => Customer::query()->findOrFail($id),
            'c' => $chat->customer_id !== null ? Customer::query()->find($chat->customer_id) : null,
            default => $record->customer_id !== null ? Customer::query()->find($record->customer_id) : null,
        };

        $chats = match (true) {
            $customer !== null => $customer->conversations()->orderByRaw('coalesce(last_message_at, created_at) desc')->latest('id')->get(),
            $chat !== null => $chat->newCollection([$chat]),
            default => new Collection,
        };

        // Records of a chat that is gone are still the contact's.
        $kept = $customer === null ? [] : ChatConsent::query()
            ->where('customer_id', $customer->id)
            ->where(fn (EloquentBuilder $query) => $query->whereNull('chat_conversation_id')->orWhereIn('chat_conversation_id', $chats->modelKeys()))
            ->get()
            ->all();

        return [
            'customer' => $customer,
            'chats' => $chats,
            'records' => $this->records->of(...$chats->all(), ...$kept, ...($record !== null ? [$record] : [])),
        ];
    }

    private function id(string $person): int
    {
        return (int) substr($person, 1);
    }

    /**
     * @param  EloquentBuilder<Appointment>  $query  The patient's visits
     * @return array<string, mixed>
     */
    private function visits(Shop $shop, EloquentBuilder $query, bool $money, Customer $customer): array
    {
        $coming = fn (EloquentBuilder $query) => $query
            ->whereIn('status', [...AppointmentStatus::upcoming(), AppointmentStatus::Arrived])
            ->where('ends_at', '>', now());
        $counts = (clone $query)->toBase()->selectRaw('status, count(*) as visits, sum(price) as paid')->groupBy('status')->get()->keyBy('status');
        $row = function (Appointment $visit) use ($shop, $money, $customer): array {
            return [
                'id' => $visit->id,
                ...$this->moment($shop, $visit->starts_at, $visit->doctor?->name),
                // One phone can book for the whole family: say whose visit it is when it is not this person's.
                'patientName' => ServiceHistory::isSamePerson($visit->patient_name, $customer->name) ? null : $visit->patient_name,
                'serviceName' => $visit->service_name,
                'status' => $visit->status->value,
                'price' => $money ? $visit->price : null,
                'note' => $visit->note,
                'url' => route('calendar.index', ['appointment' => $visit->id]),
            ];
        };
        $upcoming = (clone $query)->where($coming)->with('doctor:id,name')->orderBy('starts_at')->get();
        $next = $upcoming->first(fn (Appointment $visit): bool => in_array($visit->status, AppointmentStatus::upcoming(), true) && $visit->starts_at->gte(now()));
        $count = fn (AppointmentStatus $status): int => (int) ($counts->get($status->value)->visits ?? 0);

        return [
            'numbers' => [
                // All of them, also those of which only the record is left; the other numbers are of the visits still kept.
                'done' => $count(AppointmentStatus::Completed) + ServiceRecord::query()->where('customer_id', $customer->id)->count(),
                'noShows' => $count(AppointmentStatus::NoShow),
                'cancelled' => $count(AppointmentStatus::Cancelled),
                'next' => $next !== null ? $this->moment($shop, $next->starts_at, $next->doctor?->name) : null,
                'paid' => $money ? (int) ($counts->get(AppointmentStatus::Completed->value)->paid ?? 0) : null,
            ],
            'coming' => $upcoming->map($row)->all(),
            'past' => (clone $query)->whereNot($coming)->with('doctor:id,name')->latest('starts_at')->limit(self::PAST_VISITS)->get()->map($row)->all(),
            'earlier' => $this->services->records($customer->id, self::EARLIER_SERVICES),
            'retentionDays' => (int) config('businessos.legal.retention.visit_days'),
        ];
    }

    /**
     * A visit's day and time on the clinic's clock, with who it is with.
     *
     * @return array{date: string, time: string, doctorName: string|null}
     */
    private function moment(Shop $shop, CarbonInterface $startsAt, ?string $doctor): array
    {
        $start = ClinicTime::local($shop, $startsAt);

        return ['date' => $start->toDateString(), 'time' => $start->format('H:i'), 'doctorName' => $doctor];
    }

    private function filtered(?string $filter): Builder
    {
        return $this->records->people()
            ->when($filter === 'coming', fn (Builder $query) => $query->whereNotNull('next_at'))
            ->when($filter === 'granted', fn (Builder $query) => $query->where('answer', ConsentAnswer::Granted->value)->where('version', ChatConsentGate::version()))
            ->when($filter === 'declined', fn (Builder $query) => $query->whereIn('answer', [ConsentAnswer::Declined->value, ConsentAnswer::Withdrawn->value, ConsentAnswer::Underage->value]))
            // Never answered, or said yes to an older version of the question. Only for those who wrote.
            ->when($filter === 'none', fn (Builder $query) => $query->where('has_words', true)->where(fn (Builder $query) => $query
                ->whereNull('answer')
                ->orWhere(fn (Builder $query) => $query->where('answer', ConsentAnswer::Granted->value)->where('version', '!=', ChatConsentGate::version()))));
    }

    /**
     * To the second and with the time zone: this is a record.
     */
    private function time(?CarbonInterface $moment): ?string
    {
        if ($moment === null) {
            return null;
        }

        $local = ShopTime::local($moment)->locale(app()->getLocale());

        return $local->translatedFormat('j F Y, H:i:s').' (UTC'.$local->format('P').')';
    }
}
