<?php

namespace App\Http\Controllers;

use App\Enums\CustomerSegment;
use App\Enums\CustomerStage;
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

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Customer::class);

        $search = trim($request->string('q')->toString());
        $blacklistOnly = $request->boolean('blacklisted');
        $riskyOnly = ! $blacklistOnly && $request->boolean('risky');
        $leadsOnly = ! $blacklistOnly && ! $riskyOnly && $request->string('stage')->toString() === CustomerStage::Lead->value;
        // A buyer group from Insights (new, returning, loyal, slipping away, lost); works with search, not the other filters.
        $segment = ! $blacklistOnly && ! $riskyOnly && ! $leadsOnly ? CustomerSegment::tryFrom($request->string('segment')->toString()) : null;

        $customers = Customer::query()
            ->search($search)
            ->when($riskyOnly, fn ($query) => $query->where('refused_count', '>=', Customer::RISKY_REFUSALS))
            // The blacklist: most recently added first.
            ->when($blacklistOnly, fn ($query) => $query->blacklisted()->orderByDesc('blacklisted_at'))
            // Potential customers: whoever wrote most recently first, so follow-ups are at the top.
            ->when($leadsOnly, fn ($query) => $query->where('stage', CustomerStage::Lead)->orderByRaw('last_contacted_at desc nulls last'))
            ->when($segment !== null, fn ($query) => $query->inSegment($segment))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (Customer $customer): array => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => PhoneNormalizer::format($customer->phone),
                'instagram' => $customer->instagram_handle,
                'sourceChannel' => $customer->source_channel?->value,
                'city' => $customer->city,
                'refusedCount' => $customer->refused_count,
                'isRisky' => $customer->isRisky(),
                'isLead' => $customer->isLead(),
                'isBlacklisted' => $customer->isBlacklisted(),
                'blacklistReason' => $customer->blacklist_reason,
                'lastContact' => $customer->last_contacted_at?->locale(app()->getLocale())->diffForHumans(),
            ]);

        return Inertia::render('Customers/Index', [
            'customers' => Inertia::scroll($customers),
            'filters' => ['q' => $search, 'risky' => $riskyOnly, 'leads' => $leadsOnly, 'blacklisted' => $blacklistOnly, 'segment' => $segment?->value],
            // For "Showing 20 of 54" under the list.
            'total' => $customers->total(),
            'leadCount' => Customer::query()->where('stage', CustomerStage::Lead)->count(),
            'blacklistCount' => Customer::query()->blacklisted()->count(),
            'hasAnyCustomers' => $search === '' && ! $riskyOnly && ! $leadsOnly && ! $blacklistOnly && $segment === null ? $customers->total() > 0 : Customer::query()->exists(),
        ]);
    }

    /**
     * Suggestions while typing a buyer into the order form: a few closest matches by name, phone or Instagram.
     */
    public function lookup(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Customer::class);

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
