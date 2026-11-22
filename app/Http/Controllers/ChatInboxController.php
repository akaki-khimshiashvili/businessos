<?php

namespace App\Http\Controllers;

use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\OrderChannel;
use App\Http\Requests\Inbox\StoreChatRequest;
use App\Http\Requests\Inbox\UpdateChatRequest;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Services\Chat\ChatAnalyzer;
use App\Services\Chat\ChatPresenter;
use App\Services\Chat\LeadCapture;
use App\Services\Chat\SampleChats;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pasted buyer chats, sorted into tabs by what the buyer wants.
 */
class ChatInboxController extends Controller
{
    /**
     * Inbox piles: orders to send, questions to answer, problems to sort out, and what is handled.
     */
    private const SECTIONS = ['orders', 'questions', 'returns', 'done'];

    public function index(Request $request, ChatPresenter $presenter): Response
    {
        Gate::authorize('viewAny', ChatConversation::class);

        $questionTopics = array_map(fn (ChatIntent $intent): string => $intent->value, ChatIntent::questions());

        $filters = $request->validate([
            'section' => ['nullable', Rule::in(self::SECTIONS)],
            'topic' => ['nullable', Rule::in($questionTopics)],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        // A search looks through every chat, open or handled, whatever section it was sorted into.
        $search = trim($filters['q'] ?? '');

        /** @var array<string, int> $open Open chats per intent */
        $open = ChatConversation::query()
            ->where('status', ChatStatus::Open)
            ->selectRaw('intent, count(*) as aggregate')
            ->groupBy('intent')
            ->pluck('aggregate', 'intent')
            ->map(fn ($count): int => (int) $count)
            ->all();

        $counts = [
            'orders' => $open[ChatIntent::Order->value] ?? 0,
            'questions' => array_sum(array_intersect_key($open, array_flip($questionTopics))),
            'returns' => $open[ChatIntent::Return->value] ?? 0,
            'done' => ChatConversation::query()->where('status', ChatStatus::Done)->count(),
            'topics' => array_intersect_key($open, array_flip($questionTopics)),
        ];

        // Without a choice, open the first pile that has something in it: orders, then questions, then returns.
        $section = $filters['section']
            ?? collect(['orders', 'questions', 'returns'])->first(fn (string $name): bool => $counts[$name] > 0, 'orders');
        $topic = $section === 'questions' ? ($filters['topic'] ?? null) : null;

        $conversations = ChatConversation::query()
            ->with('customer')
            ->when($search !== '', fn ($query) => $query->search($search)
                // Chats still waiting for a reply come before handled ones.
                ->orderByRaw('case when status = ? then 0 else 1 end', [ChatStatus::Open->value]))
            ->when($search === '' && $section === 'done', fn ($query) => $query->where('status', ChatStatus::Done))
            ->when($search === '' && $section !== 'done', fn ($query) => $query->where('status', ChatStatus::Open)->whereIn('intent', match ($section) {
                'orders' => [ChatIntent::Order->value],
                'returns' => [ChatIntent::Return->value],
                default => $topic !== null ? [$topic] : $questionTopics,
            }))
            ->latest($search === '' && $section === 'done' ? 'updated_at' : 'created_at')
            ->latest('id')
            ->paginate(24)
            ->withQueryString();

        $presenter->preload($conversations->getCollection());

        return Inertia::render('Inbox/Index', [
            'conversations' => Inertia::scroll($conversations->through(fn (ChatConversation $conversation): array => $presenter->listItem($conversation))),
            'filters' => ['section' => $section, 'topic' => $topic, 'q' => $search],
            'resultCount' => $search !== '' ? $conversations->total() : null,
            'counts' => $counts,
            'openCount' => array_sum($open),
            'hasAnyChats' => $counts['done'] > 0 || $open !== [],
            'samples' => array_map(fn (array $sample): array => [...$sample, 'label' => __($sample['label'])], SampleChats::all()),
        ]);
    }

    public function store(StoreChatRequest $request, ChatAnalyzer $analyzer, LeadCapture $leads): RedirectResponse
    {
        $transcript = trim($request->string('transcript')->toString());
        $analysis = $analyzer->analyze($transcript);
        $channel = OrderChannel::from($request->string('channel')->toString());

        // Whoever wrote is kept as a customer or potential customer, even if they only asked a question.
        $customer = $leads->capture($channel, $analysis->buyerName, $analysis->phone, $analysis->city, $analysis->address);

        $conversation = ChatConversation::create([
            'customer_id' => $customer?->id,
            'created_by' => $request->user()?->id,
            'channel' => $channel,
            'status' => ChatStatus::Open,
            'intent' => $analysis->intent,
            'tags' => array_map(fn (ChatIntent $tag): string => $tag->value, $analysis->tags),
            'confidence' => $analysis->confidence,
            'analyzer' => $analyzer->name(),
            'buyer_name' => $analysis->buyerName,
            'language' => $analysis->language,
            'transcript' => $transcript,
            'messages' => $analysis->messages,
            'extracted' => $analysis->extracted(),
        ]);

        Inertia::flash('success', __('Chat sorted into “:tab”.', ['tab' => __(ucfirst($analysis->intent->section()))]));

        return redirect()->route('inbox.show', $conversation);
    }

    public function show(ChatConversation $conversation, ChatPresenter $presenter, Request $request): Response
    {
        Gate::authorize('view', $conversation);

        $conversation->load('customer');

        return Inertia::render('Inbox/Show', [
            'conversation' => $presenter->detail($conversation),
            'canDelete' => $request->user()?->can('delete', $conversation) ?? false,
        ]);
    }

    public function update(UpdateChatRequest $request, ChatConversation $conversation): RedirectResponse
    {
        $changes = $request->validated();

        if (isset($changes['intent']) && $changes['intent'] !== $conversation->intent->value) {
            // A person sorted it, so the guess is no longer a guess.
            $changes['confidence'] = 100;
            $changes['tags'] = array_values(array_diff($conversation->tags, [$changes['intent']]));
        }

        $conversation->update($changes);

        if (isset($changes['status'])) {
            Inertia::flash('success', $conversation->status === ChatStatus::Done ? __('Marked as done.') : __('Moved back to open chats.'));
        }

        return back();
    }

    /**
     * Saves the buyer of a chat that had no name or phone to recognise them by (otherwise it happens on paste).
     */
    public function saveCustomer(ChatConversation $conversation, LeadCapture $leads): RedirectResponse
    {
        Gate::authorize('update', $conversation);
        Gate::authorize('create', Customer::class);

        if ($conversation->customer_id === null) {
            $extracted = $conversation->extracted;
            $customer = $leads->capture($conversation->channel, $conversation->buyer_name, $extracted['phone'], $extracted['city'], $extracted['address'], force: true);

            $conversation->update(['customer_id' => $customer?->id]);
            Inertia::flash('success', __(':name added.', ['name' => $customer?->name]));
        }

        return back();
    }

    public function destroy(ChatConversation $conversation): RedirectResponse
    {
        Gate::authorize('delete', $conversation);

        $conversation->delete();

        Inertia::flash('success', __('Chat deleted.'));

        return redirect()->route('inbox.index');
    }
}
