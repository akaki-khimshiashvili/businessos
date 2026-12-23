<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ShopRole;
use App\Enums\Support\SupportCategory;
use App\Enums\Support\SupportStatus;
use App\Http\Controllers\Controller;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\SupportMessage;
use App\Models\SupportRequest;
use App\Models\User;
use App\Notifications\SupportReplyNotification;
use App\Services\Assistant\FirstMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Requests from shops (help, problems, ideas, billing), sorted by category and state, answered from the console. The
 * answer shows in the shop's app and reaches the person who wrote by notification and email.
 */
class AdminSupportController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'category' => ['nullable', Rule::enum(SupportCategory::class)],
            'status' => ['nullable', Rule::in(['open', 'all', ...array_map(fn (SupportStatus $status): string => $status->value, SupportStatus::cases())])],
            'sort' => ['nullable', Rule::in(['newest', 'oldest', 'updated'])],
            'q' => ['nullable', 'string', 'max:200'],
        ]);

        $status = $filters['status'] ?? 'open';
        $sort = $filters['sort'] ?? 'newest';

        $requests = $this->query()
            ->with(['shop:id,name', 'user:id,name,email'])
            ->when($filters['category'] ?? null, fn (Builder $query, string $category) => $query->where('category', $category))
            ->when($status === 'open', fn (Builder $query) => $query->whereIn('status', [SupportStatus::New, SupportStatus::InProgress]))
            ->when(! in_array($status, ['open', 'all'], true), fn (Builder $query) => $query->where('status', $status))
            ->when($filters['q'] ?? null, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
                ->where('subject', 'ilike', '%'.addcslashes($term, '%_\\').'%')
                ->orWhere('message', 'ilike', '%'.addcslashes($term, '%_\\').'%')
                ->orWhereHas('shop', fn (Builder $query) => $query->where('name', 'ilike', '%'.addcslashes($term, '%_\\').'%'))))
            ->when($sort === 'oldest', fn (Builder $query) => $query->oldest(), fn (Builder $query) => $query->latest($sort === 'updated' ? 'updated_at' : 'created_at'))
            ->paginate(30)
            ->withQueryString()
            ->through(fn (SupportRequest $support): array => $this->row($support));

        // Open requests per category, for the category tabs.
        $openByCategory = $this->query()->whereIn('status', [SupportStatus::New, SupportStatus::InProgress])
            ->select('category', DB::raw('count(*) as total'))->groupBy('category')->pluck('total', 'category');

        return Inertia::render('Admin/Requests', [
            'requests' => $requests,
            'filters' => ['category' => $filters['category'] ?? null, 'status' => $status, 'sort' => $sort, 'q' => $filters['q'] ?? null],
            'categories' => array_map(fn (SupportCategory $category): array => [
                'id' => $category->value,
                'label' => $category->label(),
                'open' => (int) ($openByCategory[$category->value] ?? 0),
            ], SupportCategory::cases()),
            'counts' => [
                'new' => $this->query()->where('status', SupportStatus::New)->count(),
                'open' => (int) $openByCategory->sum(),
            ],
        ]);
    }

    public function show(int $support): Response
    {
        $request = $this->query()->with(['shop', 'user', 'messages.user'])->findOrFail($support);

        return Inertia::render('Admin/RequestShow', [
            'request' => [
                ...$this->row($request),
                'message' => $request->message,
                'pageUrl' => $request->page_url,
                'device' => $request->user_agent,
                'messages' => $request->messages->map(fn (SupportMessage $message): array => [
                    'id' => $message->id,
                    'fromAdmin' => $message->from_admin,
                    'author' => $message->from_admin ? $message->admin_email : $message->user?->name,
                    'body' => $message->body,
                    'at' => $message->created_at->format('j M Y, H:i'),
                ])->all(),
                'internalNote' => $request->internal_note,
                'proposal' => $this->proposal($request),
            ],
            // Earlier requests from the same shop, for context.
            'history' => $this->query()->where('shop_id', $request->shop_id)->whereKeyNot($request->id)->latest()->limit(10)->get()
                ->map(fn (SupportRequest $other): array => $this->row($other))->all(),
            'statuses' => array_map(fn (SupportStatus $status): array => ['id' => $status->value, 'label' => $status->label()], SupportStatus::cases()),
        ]);
    }

    public function update(Request $request, int $support): RedirectResponse
    {
        $data = $request->validate([
            // Left out: the state stays (the shop may have closed it while the page was open).
            'status' => ['nullable', Rule::enum(SupportStatus::class)],
            'reply' => ['nullable', 'string', 'max:5000'],
            'internal_note' => ['nullable', 'string', 'max:5000'],
        ]);

        $record = $this->query()->with('shop')->findOrFail($support);
        $admin = Auth::guard('admin')->user();
        $reply = trim((string) ($data['reply'] ?? ''));
        $replied = $reply !== '';
        $newStatus = isset($data['status']) ? SupportStatus::from($data['status']) : $record->status;
        $finished = $newStatus !== $record->status && ! $newStatus->isOpen();

        if ($replied) {
            $record->messages()->create(['from_admin' => true, 'admin_email' => $admin?->email, 'body' => $reply]);
        }

        $record->update([
            // Answering a new request means someone is on it.
            'status' => $replied && $newStatus === SupportStatus::New ? SupportStatus::InProgress : $newStatus,
            'awaiting_reply' => $replied || ! $newStatus->isOpen() ? false : $record->awaiting_reply,
            'replied_at' => $replied ? now() : $record->replied_at,
            'replied_by' => $replied ? $admin?->email : $record->replied_by,
            'internal_note' => array_key_exists('internal_note', $data) ? $data['internal_note'] : $record->internal_note,
        ]);

        Log::info('Request updated in the console', ['request_id' => $record->id, 'status' => $record->status->value, 'replied' => $replied, 'admin' => $admin?->email]);

        if ($replied || $finished) {
            foreach ($this->recipients($record) as $person) {
                $person->notify(new SupportReplyNotification($record->shop_id, $record->id, $record->subject, $record->status->value, $replied));
            }
        }

        Inertia::flash('success', $replied || $finished ? 'Saved. The shop was notified.' : 'Saved.');

        return back();
    }

    /**
     * Approves or declines a clinic's new first message. Approved, its patients get it from the next chat on.
     */
    public function decide(Request $request, int $support, FirstMessage $firstMessage): RedirectResponse
    {
        $data = $request->validate([
            'approve' => ['required', 'boolean'],
            // A clinic that is told no hears why.
            'reply' => ['nullable', Rule::requiredIf(! $request->boolean('approve')), 'string', 'max:5000'],
        ]);
        $approve = $request->boolean('approve');
        $admin = Auth::guard('admin')->user();

        $record = DB::transaction(function () use ($support, $approve, $data, $admin, $firstMessage): ?SupportRequest {
            $record = $this->query()->with('shop')->lockForUpdate()->findOrFail($support);

            if (! $record->hasOpenProposal() || $record->shop?->isClinic() !== true) {
                return null;
            }

            if ($approve) {
                $firstMessage->approve($record, $admin?->email);
            }

            $locale = $record->user->locale ?? 'ka';
            $reply = trim((string) ($data['reply'] ?? ''));
            $record->messages()->create([
                'from_admin' => true,
                'admin_email' => $admin?->email,
                'body' => $reply !== '' ? $reply : __('Approved. New patients get your message from now on.', [], $locale),
            ]);
            $record->update([
                'status' => $approve ? SupportStatus::Done : SupportStatus::Declined,
                'awaiting_reply' => false,
                'replied_at' => now(),
                'replied_by' => $admin?->email,
                'proposal' => [...$record->proposal, 'decision' => $approve ? 'approved' : 'declined', 'decided_at' => now()->toIso8601String(), 'decided_by' => $admin?->email],
            ]);

            return $record;
        });

        if ($record === null) {
            Inertia::flash('error', 'This change no longer waits for a decision.');

            return back();
        }

        Log::info('First message decided in the console', ['request_id' => $record->id, 'approved' => $approve, 'admin' => $admin?->email]);

        foreach ($this->recipients($record) as $person) {
            $person->notify(new SupportReplyNotification($record->shop_id, $record->id, $record->subject, $record->status->value, true));
        }

        Inertia::flash('success', $approve ? 'Approved. New patients get the new message from now on.' : 'Declined. The clinic was told why.');

        return back();
    }

    /**
     * What a clinic wants its patients to read first, next to what they read now.
     *
     * @return array{open: bool, decision: string|null, decidedBy: string|null, languages: list<array{locale: string, now: string, proposed: string|null, question: string}>}|null
     */
    private function proposal(SupportRequest $request): ?array
    {
        $shop = $request->shop;

        if ($request->proposal === null || ! $shop instanceof Shop) {
            return null;
        }

        return [
            'open' => $request->hasOpenProposal(),
            'decision' => $request->proposal['decision'] ?? null,
            'decidedBy' => $request->proposal['decided_by'] ?? null,
            'languages' => array_map(fn (string $locale): array => [
                'locale' => $locale,
                'now' => FirstMessage::greeting($shop, $locale),
                'proposed' => $request->proposal['texts'][$locale] ?? null,
                'question' => FirstMessage::question($shop, $locale),
            ], FirstMessage::LOCALES),
        ];
    }

    /**
     * @return Builder<SupportRequest>
     */
    private function query(): Builder
    {
        return SupportRequest::withoutGlobalScope(ShopScope::class);
    }

    /**
     * Who hears about the answer: the person who wrote, or the shop's owners when they are gone.
     *
     * @return iterable<User>
     */
    private function recipients(SupportRequest $request): iterable
    {
        $author = $request->user_id !== null ? User::query()->find($request->user_id) : null;

        if ($author !== null && $request->shop instanceof Shop && $request->shop->members()->where('user_id', $author->id)->exists()) {
            return [$author];
        }

        return $request->shop instanceof Shop ? $request->shop->recipients(ShopRole::Owner) : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(SupportRequest $support): array
    {
        return [
            'id' => $support->id,
            'category' => $support->category->value,
            'categoryLabel' => $support->category->label(),
            'subject' => $support->subject,
            'preview' => mb_strimwidth($support->message, 0, 160, '…'),
            'status' => $support->status->value,
            'shop' => $support->shop === null ? null : ['id' => $support->shop->id, 'name' => $support->shop->name],
            'author' => $support->user === null ? null : ['name' => $support->user->name, 'email' => $support->user->email],
            'replied' => $support->replied_at !== null,
            'awaiting' => $support->awaiting_reply && $support->status->isOpen(),
            'createdAt' => $support->created_at->format('j M Y, H:i'),
            'ago' => $support->created_at->diffForHumans(),
        ];
    }
}
