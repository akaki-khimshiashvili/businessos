<?php

namespace App\Http\Controllers;

use App\Enums\CustomerEventType;
use App\Enums\CustomerSegment;
use App\Enums\CustomerStage;
use App\Enums\LeadLevel;
use App\Enums\OrderChannel;
use App\Http\Requests\Customers\SaveCustomerRequest;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\CustomerEvent;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Chat\LeadScoring;
use App\Services\Reports\CustomerInsights;
use App\Support\ShopTime;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller
{
    /**
     * People shown at first and added per "Load more": enough to scan, small enough to load fast on a phone.
     */
    public const PER_PAGE = 20;

    /** Lines of a person's history, and of their chats, loaded at a time. */
    public const HISTORY_PER_PAGE = 15;

    /** The "channel" of a customer nobody knows the origin of. */
    private const BY_HAND = 'manual';

    /** Where a customer came from: the channel saved for them, else Instagram when only their handle is known. */
    private const CHANNEL_SQL = "coalesce(source_channel, case when instagram_handle is not null then 'instagram' else 'manual' end)";

    public function index(Request $request, CurrentShop $currentShop): Response
    {
        Gate::authorize('viewAny', Customer::class);

        $shop = $currentShop->get();
        // An AI responder has no orders: no refusals and no buyer groups, and its own, simpler page.
        $responder = $shop?->isResponder() === true;

        $search = trim($request->string('q')->toString());
        $blacklistOnly = $request->boolean('blacklisted');
        $riskyOnly = ! $responder && ! $blacklistOnly && $request->boolean('risky');
        $lead = ! $blacklistOnly && ! $riskyOnly && in_array($request->string('lead')->toString(), ['hot', 'warm', 'write'], true) ? $request->string('lead')->toString() : null;
        $stage = ! $blacklistOnly && ! $riskyOnly && $lead === null ? CustomerStage::tryFrom($request->string('stage')->toString()) : null;
        // A buyer group from Insights (new, returning, loyal, slipping away, lost); works with search and channel, not the other filters.
        $segment = ! $responder && ! $blacklistOnly && ! $riskyOnly && $lead === null && $stage === null ? CustomerSegment::tryFrom($request->string('segment')->toString()) : null;
        $channel = $request->string('channel')->toString();
        $channel = $channel === self::BY_HAND || OrderChannel::tryFrom($channel) !== null ? $channel : null;
        $sort = $request->string('sort')->toString() === 'name' ? 'name' : 'recent';
        $seesMoney = $shop !== null && ! $responder && ($request->user()?->can('viewFinancials', $shop) ?? false);
        $seesChats = $request->user()?->can('viewAny', ChatConversation::class) ?? false;

        $customers = Customer::query()
            ->search($search)
            ->when($riskyOnly, fn ($query) => $query->where('refused_count', '>=', Customer::RISKY_REFUSALS))
            ->when($blacklistOnly, fn ($query) => $query->blacklisted())
            ->when($stage !== null, fn ($query) => $query->where('stage', $stage))
            ->when($lead === 'hot', fn ($query) => $query->leadAt(LeadLevel::Hot))
            ->when($lead === 'warm', fn ($query) => $query->leadAt(LeadLevel::Warm))
            ->when($lead === 'write', fn ($query) => $query->toWriteTo())
            ->when($segment !== null, fn ($query) => $query->inSegment($segment))
            ->when($channel !== null, fn ($query) => $query->whereRaw(self::CHANNEL_SQL.' = ?', [$channel]))
            ->select('customers.*')
            ->addSelect(['chat_id' => ChatConversation::query()->withWords()->select('id')->whereColumn('customer_id', 'customers.id')->orderByRaw('last_message_at desc nulls last')->limit(1)])
            ->withCount('orders')
            ->withExists(['events as was_hot' => fn ($query) => $query->where('type', CustomerEventType::Hot), 'events as was_warm' => fn ($query) => $query->where('type', CustomerEventType::Warm)])
            ->withMax('orders', 'created_at')
            // Latest activity first: whoever wrote or ordered last. The blacklist: most recently added first. Leads: the hot ones,
            // then whoever wrote last.
            ->when($sort === 'recent', fn ($query) => match (true) {
                $blacklistOnly => $query->orderByDesc('blacklisted_at'),
                $lead !== null => $query->orderByRaw('case when lead_level = ? then 0 else 1 end', [LeadLevel::Hot->value])->orderByRaw('last_contacted_at desc nulls last'),
                default => $query->orderByRaw('coalesce(greatest(last_contacted_at, (select max(orders.created_at) from orders where orders.customer_id = customers.id)), created_at) desc'),
            })
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(function (Customer $customer) use ($seesMoney, $seesChats): array {
                $channel = $customer->source_channel?->value ?? ($customer->instagram_handle !== null ? OrderChannel::Instagram->value : self::BY_HAND);
                $lastActivity = collect([$customer->last_contacted_at, $customer->getAttribute('orders_max_created_at')])
                    ->filter()
                    ->map(fn (mixed $date): CarbonImmutable => CarbonImmutable::parse($date))
                    ->max() ?? $customer->created_at;
                $chatId = $customer->getAttribute('chat_id');

                return [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'phone' => PhoneNormalizer::format($customer->phone),
                    'instagram' => $customer->instagram_handle,
                    'channel' => $channel,
                    'channelLabel' => $this->channelLabel($channel),
                    'city' => $customer->city,
                    'refusedCount' => $customer->refused_count,
                    'isRisky' => $customer->isRisky(),
                    'isLead' => $customer->isLead(),
                    'leadStatus' => $customer->leadStatus(),
                    'leadReason' => $customer->isLead() ? $customer->lead_reason : null,
                    // How good a lead they were at their best, once that is no longer what they are now.
                    'wasLead' => match (true) {
                        in_array($customer->leadStatus(), ['hot', 'warm', 'cold'], true) => null,
                        (bool) $customer->getAttribute('was_hot') => 'hot',
                        (bool) $customer->getAttribute('was_warm') => 'warm',
                        default => null,
                    },
                    'isBlacklisted' => $customer->isBlacklisted(),
                    'blacklistReason' => $customer->blacklist_reason,
                    'ordersCount' => (int) $customer->getAttribute('orders_count'),
                    'spent' => $seesMoney ? $customer->total_spent : null,
                    'lastActivity' => $lastActivity?->locale(app()->getLocale())->diffForHumans(),
                    'chatUrl' => $seesChats && $chatId !== null ? route('inbox.show', $chatId) : null,
                ];
            });

        $all = Customer::query()->count();

        return Inertia::render($responder ? 'Customers/Clients' : 'Customers/Index', [
            'customers' => Inertia::scroll($customers),
            'hotCount' => Customer::query()->leadAt(LeadLevel::Hot)->count(),
            'warmCount' => Customer::query()->leadAt(LeadLevel::Warm)->count(),
            'writeCount' => Customer::query()->toWriteTo()->count(),
            'thisMonth' => $responder ? $this->thisMonth() : null,
            'filters' => [
                'q' => $search,
                'lead' => $lead,
                'risky' => $riskyOnly,
                'leads' => $stage === CustomerStage::Lead,
                'buyers' => $stage === CustomerStage::Customer,
                'blacklisted' => $blacklistOnly,
                'segment' => $segment?->value,
                'channel' => $channel,
                'sort' => $sort,
            ],
            // For "Showing 20 of 54" under the list.
            'total' => $customers->total(),
            'allCount' => $all,
            'buyerCount' => Customer::query()->where('stage', CustomerStage::Customer)->count(),
            'leadCount' => Customer::query()->where('stage', CustomerStage::Lead)->count(),
            'riskyCount' => Customer::query()->where('refused_count', '>=', Customer::RISKY_REFUSALS)->count(),
            'blacklistCount' => Customer::query()->blacklisted()->count(),
            'channels' => Customer::query()
                ->selectRaw(self::CHANNEL_SQL.' as channel, count(*) as total')
                ->groupByRaw(self::CHANNEL_SQL)
                ->orderByDesc('total')
                ->toBase()
                ->get()
                ->map(fn (object $row): array => ['value' => $row->channel, 'label' => $this->channelLabel($row->channel), 'count' => (int) $row->total])
                ->all(),
            'hasAnyCustomers' => $all > 0,
        ]);
    }

    /**
     * An AI responder's month in two numbers, counted in the business's time zone. Leads: people whose hot or warm level
     * was set or last changed this month (whether or not they became a client since). Clients: leads who became a client
     * this month; people added by hand as clients are not counted.
     *
     * @return array{leads: int, clients: int}
     */
    private function thisMonth(): array
    {
        $since = ShopTime::now()->startOfMonth()->utc();

        return [
            'leads' => Customer::query()->whereIn('lead_level', [LeadLevel::Hot, LeadLevel::Warm])->where('lead_updated_at', '>=', $since)->count(),
            'clients' => Customer::query()->where('stage', CustomerStage::Customer)->where('converted_at', '>=', $since)->count(),
        ];
    }

    private function channelLabel(string $channel): string
    {
        return $channel === self::BY_HAND ? __('Added by hand') : __((OrderChannel::tryFrom($channel) ?? OrderChannel::Other)->label());
    }

    /**
     * Suggestions while typing a buyer into the order form: a few closest matches by name, phone or Instagram.
     */
    public function lookup(Request $request): JsonResponse
    {
        Gate::authorize('lookup', Customer::class);

        $search = trim($request->string('q')->toString());

        if (mb_strlen($search) < 2) {
            return response()->json(['customers' => []]);
        }

        $customers = Customer::query()
            ->search($search)
            ->orderByDesc('total_spent')
            ->orderBy('name')
            ->limit(6)
            ->get()
            ->map(fn (Customer $customer): array => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone !== null ? substr((string) PhoneNormalizer::format($customer->phone), 5) : '',
                'phoneDisplay' => PhoneNormalizer::format($customer->phone),
                'instagram' => $customer->instagram_handle ?? '',
                'city' => $customer->city ?? '',
                'address' => $customer->address ?? '',
                'isRisky' => $customer->isRisky(),
                'refusedCount' => $customer->refused_count,
                'isLead' => $customer->isLead(),
                'isBlacklisted' => $customer->isBlacklisted(),
                'blacklistReason' => $customer->blacklist_reason,
            ])->all();

        return response()->json(['customers' => $customers]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Customer::class);

        return Inertia::render('Customers/Edit', ['customer' => null]);
    }

    public function store(SaveCustomerRequest $request): RedirectResponse
    {
        $customer = Customer::create($request->validated());

        Inertia::flash('success', __(':name added.', ['name' => $customer->name]));

        return redirect()->route('customers.show', $customer);
    }

    public function show(Request $request, Customer $customer, CurrentShop $currentShop, CustomerInsights $insights): Response
    {
        Gate::authorize('view', $customer);

        $shop = $currentShop->get();

        if ($shop?->isResponder() === true) {
            return $this->showClient($request, $customer);
        }

        $withMoney = $shop !== null && ($request->user()?->can('viewFinancials', $shop) ?? false);
        $seesChats = $request->user()?->can('viewAny', ChatConversation::class) ?? false;

        return Inertia::render('Customers/Show', [
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => PhoneNormalizer::format($customer->phone),
                'phoneE164' => $customer->phone,
                'instagram' => $customer->instagram_handle,
                'facebook' => $customer->facebook_id,
                'city' => $customer->city,
                'address' => $customer->address,
                'notes' => $customer->notes,
                'refusedCount' => $customer->refused_count,
                'isRisky' => $customer->isRisky(),
                'isLead' => $customer->isLead(),
                'leadStatus' => $customer->leadStatus(),
                'leadLevel' => $customer->lead_level?->value,
                'leadReason' => $customer->lead_reason,
                'blacklist' => $this->blacklistInfo($customer),
                'sourceChannel' => $customer->source_channel?->value,
                'lastContact' => $customer->last_contacted_at?->locale(app()->getLocale())->diffForHumans(),
                'totalSpent' => $withMoney ? $customer->total_spent : null,
                'since' => $customer->created_at->locale(app()->getLocale())->translatedFormat('j F Y'),
            ],
            'orders' => $customer->orders()
                ->withCount('items')
                ->latest()
                ->limit(30)
                ->get()
                ->map(fn (Order $order): array => [
                    'id' => $order->id,
                    'number' => $order->number,
                    'date' => $order->created_at->locale(app()->getLocale())->translatedFormat('j M Y'),
                    'status' => $order->status->value,
                    'total' => $order->total,
                    'itemsCount' => (int) $order->items_count,
                ])->all(),
            'ordersCount' => $customer->orders()->count(),
            // Where they stand, what they like and every item they bought.
            'profile' => $insights->profile($customer, $withMoney, CarbonImmutable::now()),
            'history' => Inertia::scroll(fn (): LengthAwarePaginator => $this->history($customer)),
            // What they wrote about: every chat from this person, newest first. Hidden from staff without chat access.
            'chats' => Inertia::scroll(fn (): LengthAwarePaginator => $customer->conversations()
                ->withWords()
                ->when(! $seesChats, fn ($query) => $query->whereRaw('false'))
                ->latest()
                ->latest('id')
                ->paginate(self::HISTORY_PER_PAGE, ['*'], 'chats')
                ->through(fn (ChatConversation $chat): array => [
                    'id' => $chat->id,
                    'intent' => $chat->intent->value,
                    'status' => $chat->status->value,
                    'channel' => $chat->channel->value,
                    'preview' => mb_strimwidth(collect($chat->messages)->reject(fn (array $message): bool => $message['fromShop'])->pluck('text')->last() ?? '', 0, 120, '…'),
                    'date' => $chat->created_at->locale(app()->getLocale())->diffForHumans(),
                ])),
            'canEdit' => $request->user()?->can('update', $customer) ?? false,
            'canDelete' => $request->user()?->can('delete', $customer) ?? false,
            'canCreateOrder' => $request->user()?->can('create', Order::class) ?? false,
        ]);
    }

    /**
     * An AI responder's person: who they are, how interested, and their chats. Nothing about orders.
     */
    private function showClient(Request $request, Customer $customer): Response
    {
        $seesChats = $request->user()?->can('viewAny', ChatConversation::class) ?? false;

        return Inertia::render('Customers/ClientShow', [
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => PhoneNormalizer::format($customer->phone),
                'phoneE164' => $customer->phone,
                'instagram' => $customer->instagram_handle,
                'notes' => $customer->notes,
                'isLead' => $customer->isLead(),
                'leadStatus' => $customer->leadStatus(),
                'leadLevel' => $customer->lead_level?->value,
                'leadReason' => $customer->lead_reason,
                'blacklist' => $this->blacklistInfo($customer),
                'sourceChannel' => $customer->source_channel?->value,
                'lastContact' => $customer->last_contacted_at?->locale(app()->getLocale())->diffForHumans(),
                'since' => $customer->created_at->locale(app()->getLocale())->translatedFormat('j F Y'),
            ],
            'history' => Inertia::scroll(fn (): LengthAwarePaginator => $this->history($customer)),
            'chats' => Inertia::scroll(fn (): LengthAwarePaginator => $customer->conversations()
                ->withWords()
                ->when(! $seesChats, fn ($query) => $query->whereRaw('false'))
                ->latest()
                ->latest('id')
                ->paginate(self::HISTORY_PER_PAGE, ['*'], 'chats')
                ->through(fn (ChatConversation $chat): array => [
                    'id' => $chat->id,
                    'status' => $chat->status->value,
                    'channel' => $chat->channel->value,
                    'preview' => mb_strimwidth(collect($chat->messages)->reject(fn (array $message): bool => $message['fromShop'])->pluck('text')->last() ?? '', 0, 120, '…'),
                    'date' => $chat->created_at->locale(app()->getLocale())->diffForHumans(),
                ])),
            'canEdit' => $request->user()?->can('update', $customer) ?? false,
            'canDelete' => $request->user()?->can('delete', $customer) ?? false,
        ]);
    }

    /**
     * The person's history, newest first, a page at a time.
     *
     * @return LengthAwarePaginator<int, array{id: int, type: string, label: string, detail: string|null, by: string|null, date: string}>
     */
    private function history(Customer $customer): LengthAwarePaginator
    {
        return $customer->events()
            ->with('user:id,name')
            ->latest('occurred_at')
            ->latest('id')
            ->paginate(self::HISTORY_PER_PAGE, ['*'], 'history')
            ->through(fn (CustomerEvent $event): array => [
                'id' => $event->id,
                'type' => $event->type->value,
                'label' => __($event->type->label()),
                'detail' => $event->detail,
                'by' => $event->user?->name,
                'date' => ShopTime::local($event->occurred_at)->locale(app()->getLocale())->translatedFormat($event->occurred_at->isCurrentYear() ? 'j M, H:i' : 'j M Y'),
            ]);
    }

    /**
     * @return array{reason: string|null, since: string|null, by: string|null}|null
     */
    private function blacklistInfo(Customer $customer): ?array
    {
        return $customer->isBlacklisted() ? [
            'reason' => $customer->blacklist_reason,
            'since' => $customer->blacklisted_at?->locale(app()->getLocale())->translatedFormat('j F Y'),
            'by' => $customer->blacklisted_by !== null ? User::query()->whereKey($customer->blacklisted_by)->value('name') : null,
        ] : null;
    }

    public function edit(Customer $customer): Response
    {
        Gate::authorize('update', $customer);

        return Inertia::render('Customers/Edit', [
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                // Shown after the fixed +995 prefix in the form.
                'phone' => $customer->phone !== null ? substr((string) PhoneNormalizer::format($customer->phone), 5) : '',
                'instagram_handle' => $customer->instagram_handle ?? '',
                'facebook_id' => $customer->facebook_id ?? '',
                'city' => $customer->city ?? '',
                'address' => $customer->address ?? '',
                'notes' => $customer->notes ?? '',
            ],
        ]);
    }

    public function update(SaveCustomerRequest $request, Customer $customer): RedirectResponse
    {
        $customer->update($request->validated());

        Inertia::flash('success', __('Saved.'));

        return redirect()->route('customers.show', $customer);
    }

    /**
     * Someone from the team says how interested the person is: hot, warm or not a lead.
     */
    public function updateLead(Request $request, Customer $customer, LeadScoring $scoring): RedirectResponse
    {
        Gate::authorize('update', $customer);

        $scoring->setByPerson($customer, LeadLevel::from($request->validate(['level' => ['required', Rule::enum(LeadLevel::class)]])['level']));

        Inertia::flash('success', __('Saved.'));

        return back();
    }

    /**
     * A potential customer bought (or the owner wants to treat them as a customer), or the other way round.
     */
    public function updateStage(Request $request, Customer $customer, CurrentShop $currentShop): RedirectResponse
    {
        Gate::authorize('update', $customer);

        $stage = CustomerStage::from($request->validate(['stage' => ['required', Rule::enum(CustomerStage::class)]])['stage']);
        $customer->update(['stage' => $stage]);

        $responder = $currentShop->get()?->isResponder() === true;
        Inertia::flash('success', match (true) {
            $stage === CustomerStage::Customer && $responder => __(':name is now a client.', ['name' => $customer->name]),
            $stage === CustomerStage::Customer => __(':name is now a customer.', ['name' => $customer->name]),
            $responder => __(':name moved back to leads.', ['name' => $customer->name]),
            default => __(':name moved back to potential customers.', ['name' => $customer->name]),
        });

        return back();
    }

    /**
     * Puts the person on the shop's blacklist: the AI assistant stops answering all their chats, and they are flagged.
     */
    public function blacklist(Request $request, Customer $customer): RedirectResponse
    {
        Gate::authorize('update', $customer);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:300']])['reason'] ?? null;

        $customer->blacklist($request->user(), $reason);

        Inertia::flash('success', __(':name is on the blacklist. The AI assistant will not answer them.', ['name' => $customer->name]));

        return back();
    }

    public function removeFromBlacklist(Customer $customer): RedirectResponse
    {
        Gate::authorize('update', $customer);

        $customer->removeFromBlacklist();

        Inertia::flash('success', __(':name is off the blacklist.', ['name' => $customer->name]));

        return back();
    }

    public function destroy(Customer $customer): RedirectResponse
    {
        Gate::authorize('delete', $customer);

        $customer->delete();

        Inertia::flash('success', __(':name deleted.', ['name' => $customer->name]));

        return redirect()->route('customers.index');
    }
}
