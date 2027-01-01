<?php

namespace App\Http\Controllers;

use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\LeadLevel;
use App\Enums\OrderChannel;
use App\Enums\StaffPermission;
use App\Events\ChatUpdated;
use App\Http\Requests\Inbox\StoreChatRequest;
use App\Http\Requests\Inbox\UpdateChatRequest;
use App\Jobs\AnswerChatAutomatically;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\SavedReply;
use App\Models\Shop;
use App\Services\Account\SetupGuide;
use App\Services\Assistant\AssistantAllowance;
use App\Services\Assistant\ChatConsentGate;
use App\Services\Channels\ChannelMessageIngestor;
use App\Services\Channels\ChannelReplySender;
use App\Services\Channels\MetaApiException;
use App\Services\Chat\ChatClaims;
use App\Services\Chat\ChatIntake;
use App\Services\Chat\ChatPresenter;
use App\Services\Chat\LeadCapture;
use App\Services\Chat\LeadScoring;
use App\Services\Chat\SuggestedReplyDrafter;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Buyer chats (imported from connected accounts, or pasted), sorted into piles by what the buyer wants.
 */
class ChatInboxController extends Controller
{
    /**
     * Inbox piles: chats the AI assistant handed to a person, long AI chats the owner may want to check, orders to send,
     * questions to answer, problems to sort out, chats the assistant is answering, buyers blocked from AI replies, and
     * what is handled. "mine" goes across them: the chats the signed-in person has taken.
     */
    private const SECTIONS = ['mine', 'person', 'review', 'orders', 'questions', 'returns', 'ai', 'blocked', 'done'];

    /** When handled chats were finished: today by default, so the pile stays short. */
    private const DONE_PERIODS = ['today', 'yesterday', 'week', 'month', 'all'];

    /** Handled chats load a page at a time, with a button. */
    public const DONE_PER_PAGE = 12;

    public function index(Request $request, ChatPresenter $presenter, CurrentShop $currentShop, ChatClaims $claims): Response
    {
        Gate::authorize('viewAny', ChatConversation::class);

        $questionTopics = array_map(fn (ChatIntent $intent): string => $intent->value, ChatIntent::questions());

        $filters = $request->validate([
            'section' => ['nullable', Rule::in(self::SECTIONS)],
            'topic' => ['nullable', Rule::in($questionTopics)],
            'q' => ['nullable', 'string', 'max:100'],
            'period' => ['nullable', Rule::in(self::DONE_PERIODS)],
            'lead' => ['nullable', Rule::in([LeadLevel::Hot->value, LeadLevel::Warm->value])],
        ]);

        // Only hot or only warm leads, within whatever section or search is open. The piles' own counts stay as they are.
        $lead = LeadLevel::tryFrom((string) ($filters['lead'] ?? ''));

        // A search looks through every chat, open or handled, whatever section it was sorted into.
        $search = trim($filters['q'] ?? '');

        $aiEnabled = $currentShop->get()?->aiRepliesEnabled() ?? false;
        $intentsOf = fn (string $section): array => match ($section) {
            'orders' => [ChatIntent::Order->value],
            'returns' => [ChatIntent::Return->value],
            'questions' => $questionTopics,
            default => [],
        };
        // Every pile and question topic from one grouped query, sorted with the same rules as ChatConversation::section().
        $counts = array_fill_keys(self::SECTIONS, 0) + ['topics' => []];
        $groups = ChatConversation::query()
            ->withWords()
            ->selectRaw(
                'status, intent, handoff_reason is not null as handed_off, (channel_connection_id is not null and handler = ?) as by_ai,'
                .' ai_blocked_at is not null as blocked, (not review_cleared and ai_replies > ?) as long_chat, count(*) as aggregate',
                [ChatConversation::HANDLER_AI, ChatConversation::reviewAfterReplies()],
            )
            // By position: the same expressions as above, without binding the values twice.
            ->groupByRaw('1, 2, 3, 4, 5, 6')
            ->toBase()
            ->get();

        foreach ($groups as $group) {
            $section = match (true) {
                $group->status === ChatStatus::Done->value => 'done',
                (bool) $group->blocked => 'blocked',
                (bool) $group->handed_off => 'person',
                $aiEnabled && (bool) $group->by_ai && (bool) $group->long_chat => 'review',
                $aiEnabled && (bool) $group->by_ai => 'ai',
                default => (ChatIntent::tryFrom($group->intent) ?? ChatIntent::Info)->section(),
            };

            $counts[$section] += (int) $group->aggregate;

            if ($section === 'questions') {
                $counts['topics'][$group->intent] = ($counts['topics'][$group->intent] ?? 0) + (int) $group->aggregate;
            }
        }

        // Alone, there is nobody to tell who is answering what.
        $hasTeam = $claims->hasTeam($currentShop->get() ?? abort(404));
        $counts['mine'] = ! $hasTeam ? 0 : ChatConversation::query()->withWords()->claimedBy((int) $request->user()->id)->count();

        // Waiting for the team (the assistant's own chats are not, and blocked buyers are answered whenever the team likes).
        $waiting = $counts['person'] + $counts['review'] + $counts['orders'] + $counts['questions'] + $counts['returns'];

        // Without a choice, open the first pile that needs someone: handed-over chats, long AI chats, then orders, questions, returns.
        $section = $filters['section']
            ?? collect(['person', 'review', 'orders', 'questions', 'returns'])->first(fn (string $name): bool => $counts[$name] > 0, $aiEnabled && $counts['ai'] > 0 ? 'ai' : ($currentShop->get()?->isShop() === false ? 'questions' : 'orders'));
        $topic = $section === 'questions' ? ($filters['topic'] ?? null) : null;
        $showingDone = $search === '' && $section === 'done';
        $period = $showingDone ? ($filters['period'] ?? 'today') : null;

        $listed = fn (): Builder => ChatConversation::query()
            ->withWords()
            ->when($search !== '', fn ($query) => $query->search($search))
            ->when($search === '' && $section === 'mine', fn ($query) => $query->claimedBy((int) $request->user()->id))
            ->when($search === '' && $section !== 'mine', fn ($query) => $query->inSection($section, $aiEnabled, $topic !== null ? [$topic] : $intentsOf($section)))
            ->when($period !== null, fn ($query) => $this->finishedWithin($query, $period));

        $conversations = $listed()
            ->with(['customer', 'claimer:id,name'])
            // Chats still waiting for a reply come before handled ones.
            ->when($search !== '', fn ($query) => $query->orderByRaw('case when status = ? then 0 else 1 end', [ChatStatus::Open->value]))
            ->when($lead !== null, fn ($query) => $query->whereHas('customer', fn (Builder $customer) => $customer->leadAt($lead)))
            // Latest activity first: an imported thread that just got a message comes to the top.
            ->latest($showingDone ? 'updated_at' : 'last_message_at')
            ->latest('id')
            ->paginate($showingDone ? self::DONE_PER_PAGE : 24)
            ->withQueryString();

        $presenter->preload($conversations->getCollection());

        return Inertia::render('Inbox/Index', [
            'conversations' => Inertia::scroll($conversations->through(fn (ChatConversation $conversation): array => $presenter->listItem($conversation))),
            'filters' => ['section' => $section, 'topic' => $topic, 'q' => $search, 'period' => $period, 'lead' => $lead?->value],
            // How many of the chats in view are hot or warm leads, for the Leads pills.
            'leadCounts' => [
                'hot' => $listed()->whereHas('customer', fn (Builder $customer) => $customer->leadAt(LeadLevel::Hot))->count(),
                'warm' => $listed()->whereHas('customer', fn (Builder $customer) => $customer->leadAt(LeadLevel::Warm))->count(),
            ],
            // How many handled chats each period holds, for the chips above the list.
            'periodCounts' => $showingDone ? $this->donePeriodCounts() : null,
            'resultCount' => $search !== '' ? $conversations->total() : null,
            'counts' => $counts,
            // Live: its subscription tells the page a chat changed, and the page reloads the whole list. The page listens
            // through Inertia like an open chat does: a second kind of subscriber to the same channel would unsubscribe
            // the other one's when moving between the list and a chat.
            'openCount' => Inertia::live(
                fn (): int => $waiting,
                on: ChatUpdated::BROADCAST_NAME,
                channel: new PrivateChannel(ChatUpdated::channelName($currentShop->get()->id ?? 0)),
            ),
            'hasAnyChats' => array_sum(array_intersect_key($counts, array_flip(self::SECTIONS))) > 0,
            'aiEnabled' => $aiEnabled,
            'hasTeam' => $hasTeam,
            'hasConnections' => ChannelConnection::query()->exists(),
            // The plan includes AI answers but the owner has not switched them on: chats wait for a person.
            'assistantSwitchedOff' => $this->assistantSwitchedOff($request),
            // An AI responder's owner starts here, so their first-steps card does too.
            'setup' => fn (): ?array => $currentShop->get()?->isResponder() && $currentShop->isOwner() ? app(SetupGuide::class)->progress($currentShop->get()) : null,
        ]);
    }

    /**
     * Handled chats finished in a period (a chat's last change is when it was finished), in the shop's time zone.
     *
     * @param  Builder<ChatConversation>  $query
     * @return Builder<ChatConversation>
     */
    private function finishedWithin(Builder $query, string $period): Builder
    {
        $today = now()->startOfDay();

        return match ($period) {
            'today' => $query->where('updated_at', '>=', $today),
            'yesterday' => $query->where('updated_at', '>=', $today->copy()->subDay())->where('updated_at', '<', $today),
            'week' => $query->where('updated_at', '>=', $today->copy()->subDays(6)),
            'month' => $query->where('updated_at', '>=', $today->copy()->subDays(29)),
            default => $query,
        };
    }

    /**
     * @return array<string, int>
     */
    private function donePeriodCounts(): array
    {
        return collect(self::DONE_PERIODS)
            ->mapWithKeys(fn (string $period): array => [
                $period => $this->finishedWithin(ChatConversation::query()->withWords()->where('status', ChatStatus::Done), $period)->count(),
            ])
            ->all();
    }

    public function store(StoreChatRequest $request, ChatIntake $intake, CurrentShop $currentShop): RedirectResponse
    {
        $conversation = $intake->receive(
            $currentShop->get() ?? abort(404),
            $request->string('transcript')->toString(),
            OrderChannel::from($request->string('channel')->toString()),
            $request->user(),
        );

        if ($request->string('then')->toString() === 'order' && $currentShop->get()?->isShop() === true) {
            Inertia::flash('success', __('Filled in from the chat. Check everything before saving.'));

            return redirect()->route('orders.create', ['chat' => $conversation->id]);
        }

        Inertia::flash('success', __('Chat sorted into “:tab”.', ['tab' => __(ucfirst($conversation->intent->section()))]));

        return redirect()->route('inbox.show', $conversation);
    }

    public function show(ChatConversation $conversation, ChatPresenter $presenter, AssistantAllowance $allowance, CurrentShop $currentShop, ChatClaims $claims, Request $request): Response|RedirectResponse
    {
        Gate::authorize('view', $conversation);

        // An old link (an order, a visit, a notification) to a chat whose messages were deleted.
        if ($conversation->words_deleted_at !== null) {
            Inertia::flash('error', __('This chat was deleted: chats are kept for :days days after the last message.', ['days' => (int) config('businessos.legal.retention.chat_days')]));

            return redirect()->route('inbox.index');
        }

        $conversation->load(['customer', 'order', 'channelConnection']);
        $shopId = $conversation->shop_id;

        return Inertia::render('Inbox/Show', [
            // Live: a new message in this thread (or a reply sent by a teammate) shows up without reloading.
            'conversation' => Inertia::live(
                fn (): array => $presenter->detail($conversation->refresh()->load(['customer', 'order', 'channelConnection'])),
                on: ChatUpdated::BROADCAST_NAME,
                channel: new PrivateChannel(ChatUpdated::channelName($shopId)),
                throttle: 400,
            ),
            'canDelete' => $request->user()?->can('delete', $conversation) ?? false,
            'hasTeam' => $claims->hasTeam($currentShop->get() ?? abort(404)),
            // "AI suggestion": available, or why not (this month's AI replies are used up).
            'aiDrafts' => $this->aiDrafts($currentShop->get(), $allowance, $conversation),
            // The team's ready answers, put into the reply box with a tap.
            'savedReplies' => [
                'items' => SavedReply::query()->orderBy('title')->get(['id', 'title', 'body'])->toArray(),
                'canDelete' => $currentShop->isOwner(),
            ],
        ]);
    }

    public function update(UpdateChatRequest $request, ChatConversation $conversation): RedirectResponse
    {
        $changes = $request->validated();

        if (($changes['status'] ?? null) === ChatStatus::Done->value && $this->isColleagues($conversation, $request)) {
            return back();
        }

        if (isset($changes['intent']) && $changes['intent'] !== $conversation->intent->value) {
            // A person sorted it, so the guess is no longer a guess.
            $changes['confidence'] = 100;
            $changes['tags'] = array_values(array_diff($conversation->tags, [$changes['intent']]));
        }

        $conversation->fill($changes);

        // "Finished": the next time this buyer writes, the assistant answers again.
        if (($changes['status'] ?? null) === ChatStatus::Done->value) {
            $conversation->handBackToAi();
        }

        $conversation->save();

        if (isset($changes['status'])) {
            // Colleagues with this chat or the list open see it is finished (or back).
            ChatUpdated::dispatch($conversation->shop_id, $conversation->id);
            Inertia::flash('success', $conversation->status === ChatStatus::Done ? __('Marked as done.') : __('Moved back to open chats.'));
        }

        return back();
    }

    /**
     * A photo, video, voice note or file from the chat (or the picture of the post it answers), from private storage.
     * Reached through short-lived signed links only.
     */
    public function media(ChatConversation $conversation, string $media): StreamedResponse
    {
        Gate::authorize('view', $conversation);

        $path = null;

        foreach ($conversation->messages as $message) {
            if ($media === 'context-'.($message['mid'] ?? '')) {
                $path = $message['context']['imagePath'] ?? null;
            }

            foreach ($message['media'] ?? [] as $item) {
                if ($item['id'] === $media) {
                    $path = $item['path'];
                }
            }
        }

        $disk = Storage::disk(config('filesystems.default'));
        abort_if($path === null || ! $disk->exists($path), 404);

        $headers = ['Cache-Control' => 'private, max-age=1800'];

        // A buyer sent this file, and its type is read from its contents: only pictures, video, audio and PDFs may open
        // in the browser. Anything else (a web page, an SVG) would run as part of this app, so it is downloaded instead.
        if (preg_match('#^(image/(jpeg|png|webp|gif)$|video/|audio/|application/pdf$)#', (string) $disk->mimeType($path)) !== 1) {
            return $disk->download($path, null, [...$headers, 'Content-Type' => 'application/octet-stream']);
        }

        return $disk->response($path, null, $headers);
    }

    /**
     * "I will answer" / "Take over": the chat is this person's. Colleagues see their name and cannot write in it, and the
     * AI assistant stops answering this buyer until the chat is finished. A chat a colleague has is only taken with `instead`.
     * `quiet` is sent by the reply box, which takes a free chat as soon as someone starts typing.
     */
    public function takeOver(Request $request, ChatConversation $conversation, ChatClaims $claims): RedirectResponse
    {
        Gate::authorize('update', $conversation);

        $quiet = $request->boolean('quiet');
        $fromAssistant = ! $quiet && $conversation->isAnsweredByAi();

        if (! $claims->take($conversation, $request->user(), $request->boolean('instead'), fromAssistant: ! $quiet)) {
            Inertia::flash('error', __(':name is already answering this chat.', ['name' => $conversation->claimer()->value('name')]));
        } elseif (! $quiet && $conversation->status !== ChatStatus::Open) {
            // A colleague finished it while this page was open.
            Inertia::flash('error', __('This chat is already finished.'));
        } elseif (! $quiet) {
            Inertia::flash('success', $fromAssistant ? __('You are answering this chat now. The assistant will not reply to it.') : __('You are answering this chat now.'));
        }

        // From a card in the list: straight into the chat.
        return $request->boolean('open') ? redirect()->route('inbox.show', $conversation) : back();
    }

    /**
     * The person who took the chat lets a colleague have it.
     */
    public function release(Request $request, ChatConversation $conversation, ChatClaims $claims): RedirectResponse
    {
        Gate::authorize('update', $conversation);
        $claims->release($conversation, $request->user());
        Inertia::flash('success', __('Anyone on the team can answer this chat now.'));

        return back();
    }

    /**
     * The owner checked a long AI chat ("Might need help") and lets the assistant carry on with it.
     */
    public function looksFine(ChatConversation $conversation): RedirectResponse
    {
        Gate::authorize('update', $conversation);

        $conversation->update(['review_cleared' => true]);
        ChatUpdated::dispatch($conversation->shop_id, $conversation->id);

        Inertia::flash('success', __('The assistant keeps answering this chat.'));

        return back();
    }

    /**
     * Blocks the buyer from AI replies (someone wasting the shop's AI replies): only people answer them from now on.
     * The buyer goes on the shop's blacklist (Customers), saved as a customer first if they were not yet, so every
     * chat of theirs stays blocked and the team sees them there.
     */
    public function block(Request $request, ChatConversation $conversation, LeadCapture $leads): RedirectResponse
    {
        Gate::authorize('update', $conversation);
        abort_unless($conversation->isImported(), 404);

        // Blacklisting a buyer (and so blocking their other chats) is a Customers action; a chat-only person blocks the
        // assistant on this one chat without touching the shared blacklist.
        $mayBlacklist = app(CurrentShop::class)->allows(StaffPermission::Customers);

        if (! $conversation->isBlockedFromAi()) {
            $conversation->blockFromAi($request->user());

            if ($mayBlacklist && $conversation->customer_id === null) {
                $extracted = $conversation->extracted;
                $conversation->customer_id = $leads->capture($conversation->channel, $conversation->buyer_name, $extracted['phone'], $extracted['city'], $extracted['address'], force: true)?->id;
            }

            $conversation->save();

            if ($mayBlacklist) {
                $conversation->customer?->blacklist($request->user(), __('Blocked from AI replies in a chat'));
            }

            ChatUpdated::dispatch($conversation->shop_id, $conversation->id);
        }

        // A clinic has no Customers page to point at.
        Inertia::flash('success', app(CurrentShop::class)->get()?->hasBookings() === true || ! $mayBlacklist
            ? __('Blocked from AI replies. The chat waits for you in “Blocked from AI”.')
            : __('Blocked from AI replies and added to the blacklist (Customers). The chat waits for you in “Blocked from AI”.'));

        return back();
    }

    /**
     * "Let AI answer": someone from the team hands the chat back to the assistant mid-conversation (after taking it over,
     * writing to the buyer themselves, or a handover). If the buyer's last message is still unanswered, it answers it now.
     */
    public function resumeAi(Request $request, ChatConversation $conversation, CurrentShop $currentShop, AssistantAllowance $allowance): RedirectResponse
    {
        Gate::authorize('update', $conversation);
        $shop = $currentShop->get() ?? abort(404);

        if ($this->isColleagues($conversation, $request)) {
            return back();
        }

        if (! $conversation->canResumeAi($shop->aiRepliesEnabled())) {
            Inertia::flash('error', __('The assistant cannot take this chat right now.'));

            return back();
        }

        if (! $allowance->hasRepliesLeft($shop)) {
            Inertia::flash('error', __('No AI replies are left this month. Add replies on the Plan page to let the assistant answer.'));

            return back();
        }

        $conversation->resumeAi();
        $conversation->save();
        ChatUpdated::dispatch($conversation->shop_id, $conversation->id);

        $last = collect($conversation->currentMessages())->reject(fn (array $message): bool => ($message['comment'] ?? false) === true)->last();

        if ($last !== null && ! $last['fromShop']) {
            AnswerChatAutomatically::dispatch($conversation->id);
        }

        Inertia::flash('success', __('The assistant is answering this chat again. Write to the buyer any time to take it back.'));

        return back();
    }

    /**
     * Lifts the block: the assistant can answer this buyer again ("Let AI answer", or after the chat is finished).
     */
    public function unblock(ChatConversation $conversation): RedirectResponse
    {
        Gate::authorize('update', $conversation);

        if ($conversation->isBlockedFromAi()) {
            $conversation->unblockFromAi();
            $conversation->save();
            // Taking a buyer off the blacklist (which also unblocks their other chats) is a Customers action.
            if (app(CurrentShop::class)->allows(StaffPermission::Customers)) {
                $conversation->customer?->removeFromBlacklist();
            }
            ChatUpdated::dispatch($conversation->shop_id, $conversation->id);
        }

        Inertia::flash('success', __('Unblocked. Press “Let AI answer” for the assistant to take this chat back.'));

        return back();
    }

    /**
     * Sends the reply into the buyer's Messenger / Instagram thread (imported chats, within Meta's 24-hour window).
     */
    public function reply(Request $request, ChatConversation $conversation, ChannelReplySender $sender, ChatClaims $claims): RedirectResponse
    {
        Gate::authorize('update', $conversation);
        $text = trim((string) $request->validate(['text' => ['required', 'string', 'max:2000']])['text']);

        // Before anything goes out: of two people sending at the same moment, only the first one's message reaches the buyer.
        if (! $claims->take($conversation, $request->user())) {
            throw ValidationException::withMessages(['text' => __(':name is already answering this chat. Your message was not sent.', ['name' => $conversation->claimer()->value('name')])]);
        }

        $conversation->load('channelConnection');

        try {
            $sender->send($conversation, $text, $request->user());
        } catch (MetaApiException $exception) {
            throw ValidationException::withMessages(['text' => $exception->getMessage()]);
        }

        Inertia::flash('success', __('Sent.'));

        return back();
    }

    /**
     * "AI suggestion": the assistant reads the chat and drafts what to write to the buyer now. Only on request,
     * so no AI is spent on chats nobody asks about. Null when it has nothing sensible to suggest.
     */
    public function suggest(ChatConversation $conversation, SuggestedReplyDrafter $drafter, AssistantAllowance $allowance, CurrentShop $currentShop): JsonResponse
    {
        Gate::authorize('update', $conversation);
        $availability = $this->aiDrafts($currentShop->get(), $allowance, $conversation);

        // Writing to buyers is what AI replies pay for: none once they are used up.
        if (! $availability['allowed']) {
            return response()->json(['reply' => null, 'blocked' => $availability['reason']], 403);
        }

        $reply = $drafter->suggest($conversation);

        // A suggestion that came back counts as one AI reply, sent or not.
        if ($reply !== null) {
            $allowance->record($conversation, $currentShop->get());
        }

        return response()->json(['reply' => $reply]);
    }

    /**
     * Whether the team may ask the AI for replies, and why not when it may not.
     *
     * @return array{allowed: bool, reason: 'used_up'|'no_consent'|null}
     */
    private function aiDrafts(?Shop $shop, AssistantAllowance $allowance, ChatConversation $conversation): array
    {
        // A suggestion sends the chat to the AI too: not without the patient's yes.
        if (! app(ChatConsentGate::class)->allows($shop, $conversation)) {
            return ['allowed' => false, 'reason' => 'no_consent'];
        }

        return $shop !== null && $allowance->mayDraftReplies($shop) ? ['allowed' => true, 'reason' => null] : ['allowed' => false, 'reason' => 'used_up'];
    }

    /**
     * Someone from the team says how interested the buyer is: hot, warm or not a lead. Automatic signals stop changing it.
     */
    public function lead(Request $request, ChatConversation $conversation, LeadScoring $scoring): RedirectResponse
    {
        Gate::authorize('update', $conversation);
        $level = LeadLevel::from($request->validate(['level' => ['required', Rule::enum(LeadLevel::class)]])['level']);

        $customer = $conversation->customer_id !== null ? Customer::query()->find($conversation->customer_id) : null;
        abort_if($customer === null, 404);

        $scoring->setByPerson($customer, $level);

        Inertia::flash('success', __('Saved.'));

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

        // Meta may deliver the last minutes of this thread again: they must not rebuild the chat.
        ChannelMessageIngestor::rememberCleared($conversation);
        $conversation->delete();

        Inertia::flash('success', __('Chat deleted.'));

        return redirect()->route('inbox.index');
    }

    /**
     * A chat a colleague is answering is not finished or given to the assistant behind their back: says who has it.
     */
    private function isColleagues(ChatConversation $conversation, Request $request): bool
    {
        if (! $conversation->isClaimedByOther((int) $request->user()->id)) {
            return false;
        }

        Inertia::flash('error', __(':name is already answering this chat.', ['name' => $conversation->claimer()->value('name')]));

        return true;
    }

    /**
     * Whether to remind the owner that the AI could answer these chats but is switched off.
     */
    private function assistantSwitchedOff(Request $request): bool
    {
        $shop = app(CurrentShop::class)->get();

        return $shop !== null
            && ($request->user()?->can('update', $shop) ?? false)
            && ($shop->settings['ai_replies'] ?? false) !== true;
    }
}
