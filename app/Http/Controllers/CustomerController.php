<?php

namespace App\Http\Controllers;

use App\Enums\CustomerSegment;
use App\Enums\CustomerStage;
use App\Enums\OrderChannel;
use App\Http\Requests\Customers\SaveCustomerRequest;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Reports\CustomerInsights;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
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

    /** The "channel" of a customer nobody knows the origin of. */
    private const BY_HAND = 'manual';

    /** Where a customer came from: the channel saved for them, else Instagram when only their handle is known. */
    private const CHANNEL_SQL = "coalesce(source_channel, case when instagram_handle is not null then 'instagram' else 'manual' end)";

    public function index(Request $request, CurrentShop $currentShop): Response
    {
        Gate::authorize('viewAny', Customer::class);

        $search = trim($request->string('q')->toString());
        $blacklistOnly = $request->boolean('blacklisted');
        $riskyOnly = ! $blacklistOnly && $request->boolean('risky');
        $stage = ! $blacklistOnly && ! $riskyOnly ? CustomerStage::tryFrom($request->string('stage')->toString()) : null;
        // A buyer group from Insights (new, returning, loyal, slipping away, lost); works with search and channel, not the other filters.
        $segment = ! $blacklistOnly && ! $riskyOnly && $stage === null ? CustomerSegment::tryFrom($request->string('segment')->toString()) : null;
        $channel = $request->string('channel')->toString();
        $channel = $channel === self::BY_HAND || OrderChannel::tryFrom($channel) !== null ? $channel : null;
        $sort = $request->string('sort')->toString() === 'name' ? 'name' : 'recent';
        $shop = $currentShop->get();
        $seesMoney = $shop !== null && ($request->user()?->can('viewFinancials', $shop) ?? false);
        $seesChats = $request->user()?->can('viewAny', ChatConversation::class) ?? false;

        $customers = Customer::query()
            ->search($search)
            ->when($riskyOnly, fn ($query) => $query->where('refused_count', '>=', Customer::RISKY_REFUSALS))
            ->when($blacklistOnly, fn ($query) => $query->blacklisted())
            ->when($stage !== null, fn ($query) => $query->where('stage', $stage))
            ->when($segment !== null, fn ($query) => $query->inSegment($segment))
            ->when($channel !== null, fn ($query) => $query->whereRaw(self::CHANNEL_SQL.' = ?', [$channel]))
            ->select('customers.*')
            ->addSelect(['chat_id' => ChatConversation::query()->select('id')->whereColumn('customer_id', 'customers.id')->orderByRaw('last_message_at desc nulls last')->limit(1)])
            ->withCount('orders')
            ->withMax('orders', 'created_at')
            // Latest activity first: whoever wrote or ordered last. The blacklist: most recently added first.
            ->when($sort === 'recent', fn ($query) => $blacklistOnly
                ? $query->orderByDesc('blacklisted_at')
                : $query->orderByRaw('coalesce(greatest(last_contacted_at, (select max(orders.created_at) from orders where orders.customer_id = customers.id)), created_at) desc'))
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
                    'isBlacklisted' => $customer->isBlacklisted(),
                    'blacklistReason' => $customer->blacklist_reason,
                    'ordersCount' => (int) $customer->getAttribute('orders_count'),
                    'spent' => $seesMoney ? $customer->total_spent : null,
                    'lastActivity' => $lastActivity?->locale(app()->getLocale())->diffForHumans(),
                    'chatUrl' => $seesChats && $chatId !== null ? route('inbox.show', $chatId) : null,
                ];
            });

        $all = Customer::query()->count();

        return Inertia::render('Customers/Index', [
            'customers' => Inertia::scroll($customers),
            'filters' => [
                'q' => $search,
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
        $withMoney = $shop !== null && ($request->user()?->can('viewFinancials', $shop) ?? false);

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
                'blacklist' => $customer->isBlacklisted() ? [
                    'reason' => $customer->blacklist_reason,
                    'since' => $customer->blacklisted_at?->locale(app()->getLocale())->translatedFormat('j F Y'),
                    'by' => $customer->blacklisted_by !== null ? User::query()->whereKey($customer->blacklisted_by)->value('name') : null,
                ] : null,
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
            // What they wrote about: every pasted chat from this person, newest first.
            'chats' => $customer->conversations()
                ->latest()
                ->limit(20)
                ->get()
                ->map(fn (ChatConversation $chat): array => [
                    'id' => $chat->id,
                    'intent' => $chat->intent->value,
                    'status' => $chat->status->value,
                    'channel' => $chat->channel->value,
                    'preview' => mb_strimwidth(collect($chat->messages)->reject(fn (array $message): bool => $message['fromShop'])->pluck('text')->last() ?? '', 0, 120, '…'),
                    'date' => $chat->created_at->locale(app()->getLocale())->diffForHumans(),
                ])->all(),
            'canEdit' => $request->user()?->can('update', $customer) ?? false,
            'canDelete' => $request->user()?->can('delete', $customer) ?? false,
            'canCreateOrder' => $request->user()?->can('create', Order::class) ?? false,
        ]);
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
     * A potential customer bought (or the owner wants to treat them as a customer), or the other way round.
     */
    public function updateStage(Request $request, Customer $customer): RedirectResponse
    {
        Gate::authorize('update', $customer);

        $stage = CustomerStage::from($request->validate(['stage' => ['required', Rule::enum(CustomerStage::class)]])['stage']);
        $customer->update(['stage' => $stage]);

        Inertia::flash('success', $stage === CustomerStage::Customer ? __(':name is now a customer.', ['name' => $customer->name]) : __(':name moved back to potential customers.', ['name' => $customer->name]));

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
