<?php

namespace App\Http\Controllers\Clinic;

use App\Enums\ChatStatus;
use App\Enums\ConsentAnswer;
use App\Enums\HandoffReason;
use App\Http\Controllers\Controller;
use App\Models\ChatConsent;
use App\Models\ChatConversation;
use App\Services\Assistant\ChatConsentGate;
use App\Services\Assistant\ConsentRecords;
use App\Services\Chat\ChatPresenter;
use App\Support\ShopTime;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A clinic's patients: everyone who wrote, what each answered about the AI assistant, and the record that proves it.
 * The team reads them; only the owner deletes.
 *
 * A person is addressed as "c12" (their chat) or "r5" (a record whose chat is gone).
 */
class PatientController extends Controller
{
    private const PER_PAGE = 30;

    private const FILTERS = ['granted', 'declined', 'none'];

    public function __construct(private ConsentRecords $records, private ChatPresenter $presenter, private CurrentShop $currentShop) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ChatConversation::class);

        $filter = in_array($request->query('answer'), self::FILTERS, true) ? $request->query('answer') : null;
        $search = mb_substr(trim($request->string('q')->toString()), 0, 100);

        $people = $this->answered($filter)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
                $digits = preg_replace('/\D+/', '', $search) ?? '';

                $query->where(fn (Builder $query) => $query
                    ->whereRaw('lower(name) like ?', [$like])
                    ->orWhereRaw('lower(account) like ?', [$like])
                    ->when(strlen($digits) >= 3, fn (Builder $query) => $query->orWhere('phone', 'like', '%'.$digits.'%')));
            })
            // Someone waiting for their data to be deleted comes first.
            ->orderByDesc('wants_deletion')
            ->orderByDesc('wrote_at')
            ->orderBy('kind')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(function (object $person): array {
                $answer = $person->answer !== null ? ConsentAnswer::from($person->answer) : null;

                return [
                    'key' => $person->kind.$person->id,
                    'name' => $person->name,
                    'phone' => $person->phone,
                    'channel' => $person->channel,
                    'wantsDeletion' => (bool) $person->wants_deletion,
                    'consent' => $this->presenter->consentAnswer($answer, $person->version, $person->answered_at !== null ? Carbon::parse($person->answered_at) : null),
                ];
            });

        return Inertia::render('Patients/Index', [
            'people' => Inertia::scroll($people),
            'filters' => ['answer' => $filter, 'q' => $search],
            'counts' => [
                'all' => $this->answered(null)->count(),
                ...collect(self::FILTERS)->mapWithKeys(fn (string $answer): array => [$answer => $this->answered($answer)->count()])->all(),
            ],
        ]);
    }

    public function show(string $person): Response
    {
        $found = $this->find($person);
        $records = $this->records->of($found);
        $chat = $found instanceof ChatConversation ? $found : null;
        $latest = $records->first();
        $customer = $chat?->customer;

        return Inertia::render('Patients/Show', [
            'person' => [
                'key' => $person,
                'name' => $customer->name ?? $latest->contact_name ?? $chat->buyer_name ?? $latest?->contact_account,
                'account' => $chat->buyer_name ?? $latest?->contact_account,
                'phone' => $customer->phone ?? $latest?->contact_phone,
                'channel' => $chat->channel->value ?? $latest?->channel,
                'consent' => $chat !== null
                    ? $this->presenter->consent($chat)
                    : $this->presenter->consentAnswer($latest?->answer, $latest?->version, $latest?->replied_at ?? $latest?->created_at),
                'wantsDeletion' => $chat !== null && $chat->status === ChatStatus::Open && $chat->handoff_reason === HandoffReason::DeleteData,
                // A chat whose messages were deleted for being old has nothing to open.
                'chatUrl' => $chat !== null && $chat->words_deleted_at === null ? route('inbox.show', $chat->id) : null,
            ],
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
        ]);
    }

    /**
     * Deletes the records of what this person answered. They are asked again if they write.
     */
    public function destroyRecords(string $person): RedirectResponse
    {
        abort_unless($this->currentShop->isOwner(), 403);

        $found = $this->find($person);
        $this->records->forget($found);
        Inertia::flash('success', __('Record deleted.'));

        return $found instanceof ChatConversation && ChatConversation::query()->whereKey($found->id)->whereNotNull('channel_connection_id')->exists()
            ? redirect()->route('patients.show', $person)
            : redirect()->route('patients.index');
    }

    /**
     * Deletes the person's chat, records and contact.
     */
    public function destroy(string $person): RedirectResponse
    {
        abort_unless($this->currentShop->isOwner(), 403);

        $this->records->erase($this->find($person));
        Inertia::flash('success', __('The patient’s data was deleted.'));

        return redirect()->route('patients.index');
    }

    private function find(string $person): ChatConversation|ChatConsent
    {
        Gate::authorize('viewAny', ChatConversation::class);
        $id = (int) substr($person, 1);

        return $person[0] === 'c' ? ChatConversation::query()->with('customer')->findOrFail($id) : ChatConsent::query()->findOrFail($id);
    }

    private function answered(?string $answer): Builder
    {
        return $this->records->people()
            ->when($answer === 'granted', fn (Builder $query) => $query->where('answer', ConsentAnswer::Granted->value)->where('version', ChatConsentGate::version()))
            ->when($answer === 'declined', fn (Builder $query) => $query->whereIn('answer', [ConsentAnswer::Declined->value, ConsentAnswer::Withdrawn->value, ConsentAnswer::Underage->value]))
            // Never answered, or said yes to an older version of the question.
            ->when($answer === 'none', fn (Builder $query) => $query->where(fn (Builder $query) => $query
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
