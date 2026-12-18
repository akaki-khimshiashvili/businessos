<?php

namespace App\Http\Controllers;

use App\Http\Requests\Services\SaveServiceRequest;
use App\Models\Doctor;
use App\Models\ProfileDraft;
use App\Models\Service;
use App\Services\Booking\ScheduleReview;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A clinic's services: the list the patients are quoted from.
 */
class ServiceController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private ScheduleReview $review) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Service::class);

        $isClinic = $this->currentShop->get()?->isClinic() ?? false;

        return Inertia::render('Services/Index', [
            'services' => Service::query()
                ->withCount(['doctors' => fn ($query) => $query->where('is_active', true)])
                ->when($isClinic, fn ($query) => $query->with(['doctors' => fn ($doctors) => $doctors->where('is_active', true)]))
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
                    'doctors' => $isClinic ? $service->doctors->map(fn (Doctor $doctor): array => [
                        'id' => $doctor->id,
                        'duration' => $doctor->pivot->duration_minutes,
                        'priceInput' => Money::toInput($doctor->pivot->price),
                        'note' => $doctor->pivot->note,
                    ])->values()->all() : [],
                ]),
            // Active doctors a service can be given to (clinics only).
            'doctors' => $isClinic ? Doctor::query()->where('is_active', true)->orderBy('position')->orderBy('id')->get(['id', 'name', 'color'])->map(fn (Doctor $doctor): array => ['id' => $doctor->id, 'name' => $doctor->name, 'color' => $doctor->color])->all() : [],
            'canManage' => $request->user()?->can('create', Service::class) ?? false,
            'profileDraft' => ProfileDraft::bannerFor($request->user()),
        ]);
    }

    public function store(SaveServiceRequest $request): RedirectResponse
    {
        DB::transaction(function () use ($request): void {
            $service = Service::create($request->serviceAttributes());
            $this->syncDoctors($service, $request->doctorLinks());
        });

        if ($request->doctorLinks() !== null) {
            $this->review->run($request->user());
        }

        Inertia::flash('success', __('Service saved.'));

        return back();
    }

    public function update(SaveServiceRequest $request, Service $service): RedirectResponse
    {
        DB::transaction(function () use ($request, $service): void {
            $service->update($request->serviceAttributes());
            $this->syncDoctors($service, $request->doctorLinks());
        });

        if ($request->doctorLinks() !== null) {
            $this->review->run($request->user());
        }

        Inertia::flash('success', __('Service saved.'));

        return back();
    }

    /**
     * Gives the service to exactly the chosen active doctors. Links to doctors who are switched off are kept: they are
     * not on the list, so saving it must not forget them.
     *
     * @param  array<int, array{duration_minutes: int|null, price: int|null, note: string|null}>|null  $links
     */
    private function syncDoctors(Service $service, ?array $links): void
    {
        if ($links === null) {
            return;
        }

        $activeIds = Doctor::query()->where('is_active', true)->pluck('id')->all();
        $service->doctors()->detach(array_values(array_diff($activeIds, array_keys($links))));
        $service->doctors()->syncWithoutDetaching($links);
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
