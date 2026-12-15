<?php

namespace App\Http\Controllers;

use App\Http\Requests\Services\SaveServiceRequest;
use App\Models\ProfileDraft;
use App\Models\Service;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A clinic's services: the list the patients are quoted from.
 */
class ServiceController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Service::class);

        return Inertia::render('Services/Index', [
            'services' => Service::query()
                ->withCount(['doctors' => fn ($query) => $query->where('is_active', true)])
                // Grouped on screen by category, those without one last.
                ->orderByRaw('category is null')->orderBy('category')->orderBy('name')
                ->get()
                ->map(fn (Service $service): array => [
                    'id' => $service->id,
                    'name' => $service->name,
                    'category' => $service->category,
                    'description' => $service->description,
                    'price' => $service->price,
                    'priceInput' => Money::toInput($service->price),
                    'priceFrom' => $service->price_from,
                    'duration' => $service->duration_minutes,
                    'isActive' => $service->is_active,
                    'doctorsCount' => (int) $service->getAttribute('doctors_count'),
                ]),
            'canManage' => $request->user()?->can('create', Service::class) ?? false,
            'profileDraft' => ProfileDraft::bannerFor($request->user()),
        ]);
    }

    public function store(SaveServiceRequest $request): RedirectResponse
    {
        Service::create($request->serviceAttributes());
        Inertia::flash('success', __('Service saved.'));

        return back();
    }

    public function update(SaveServiceRequest $request, Service $service): RedirectResponse
    {
        $service->update($request->serviceAttributes());
        Inertia::flash('success', __('Service saved.'));

        return back();
    }

    /**
     * The on/off switch in the list: an inactive service is kept but never offered to patients.
     */
    public function toggle(Request $request, Service $service): RedirectResponse
    {
        Gate::authorize('update', $service);

        $service->update(['is_active' => (bool) $request->validate(['is_active' => ['required', 'boolean']])['is_active']]);

        return back();
    }

    public function destroy(Service $service): RedirectResponse
    {
        Gate::authorize('delete', $service);

        $service->delete();
        Inertia::flash('success', __('Service deleted.'));

        return back();
    }
}
