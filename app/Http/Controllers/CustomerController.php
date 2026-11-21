<?php

namespace App\Http\Controllers;

use App\Http\Requests\Customers\SaveCustomerRequest;
use App\Models\Customer;
use App\Models\Order;
use App\Services\Auth\PhoneNormalizer;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Customer::class);

        $search = trim($request->string('q')->toString());
        $riskyOnly = $request->boolean('risky');

        $customers = Customer::query()
            ->search($search)
            ->when($riskyOnly, fn ($query) => $query->where('refused_count', '>=', Customer::RISKY_REFUSALS))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(30)
            ->withQueryString()
            ->through(fn (Customer $customer): array => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => PhoneNormalizer::format($customer->phone),
                'instagram' => $customer->instagram_handle,
                'city' => $customer->city,
                'refusedCount' => $customer->refused_count,
                'isRisky' => $customer->isRisky(),
            ]);

        return Inertia::render('Customers/Index', [
            'customers' => Inertia::scroll($customers),
            'filters' => ['q' => $search, 'risky' => $riskyOnly],
            'hasAnyCustomers' => $search === '' && ! $riskyOnly ? $customers->total() > 0 : Customer::query()->exists(),
        ]);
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

    public function show(Request $request, Customer $customer, CurrentShop $currentShop): Response
    {
        Gate::authorize('view', $customer);

        $shop = $currentShop->get();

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
                'totalSpent' => $shop !== null && ($request->user()?->can('viewFinancials', $shop) ?? false) ? $customer->total_spent : null,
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
            'canEdit' => $request->user()?->can('update', $customer) ?? false,
            'canDelete' => $request->user()?->can('delete', $customer) ?? false,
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

    public function destroy(Customer $customer): RedirectResponse
    {
        Gate::authorize('delete', $customer);

        $customer->delete();

        Inertia::flash('success', __(':name deleted.', ['name' => $customer->name]));

        return redirect()->route('customers.index');
    }
}
