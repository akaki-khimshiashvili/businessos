<?php

namespace App\Http\Controllers\Clinic;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clinic\SaveDoctorServicesRequest;
use App\Http\Requests\Clinic\SaveScheduleRequest;
use App\Models\Doctor;
use App\Models\Service;
use App\Models\TimeOff;
use App\Rules\ScheduleIntervals;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\DoctorScheduleSaver;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use App\Support\Terms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "My schedule": a doctor's own working days and hours, date exceptions, time off and booking preferences. The owner opens
 * the same page for any doctor (?doctor=).
 */
class MyScheduleController extends Controller
{
    public function __construct(private CurrentShop $currentShop) {}

    public function edit(Request $request): Response|RedirectResponse
    {
        $shop = $this->currentShop->get();
        $doctor = $request->filled('doctor')
            ? Doctor::query()->findOrFail($request->integer('doctor'))
            : Doctor::query()->where('user_id', $request->user()->id)->first();

        if ($doctor === null) {
            // An owner who is not a doctor picks one on the list; anyone else has no schedule.
            abort_unless($request->user()->can('viewAny', Doctor::class), 404);

            return redirect()->route('doctors.index');
        }

        Gate::authorize('manageSchedule', $doctor);

        $doctor->load([
            'services',
            'hours',
            'dateHours' => fn ($query) => $query->where('date', '>=', ClinicTime::today($shop)),
            'timeOff' => fn ($query) => $query->where('ends_at', '>', now())->orderBy('starts_at'),
        ]);
        $rules = BookingRules::for($shop);
        $shortest = $doctor->services->isEmpty() ? null : $doctor->services->map(fn (Service $service): int => $doctor->durationFor($service))->min();

        return Inertia::render('Calendar/MySchedule', [
            'doctor' => [
                'id' => $doctor->id,
                'name' => $doctor->name,
                'color' => $doctor->color,
                'isMe' => $doctor->user_id === $request->user()->id,
                'specialty' => $doctor->specialty,
                'profile' => $doctor->profileForPage(),
                'acceptsBookings' => $doctor->accepts_bookings,
                'usesClinicHours' => $doctor->uses_clinic_hours && $doctor->hours->isEmpty(),
                'hours' => $doctor->hours->map(fn ($row): array => ['weekday' => $row->weekday, 'start' => $row->starts_at, 'end' => $row->ends_at])->values()->all(),
                'preferences' => [
                    'slotStep' => $doctor->slot_step_minutes,
                    'buffer' => $doctor->buffer_minutes,
                    'minNotice' => $doctor->min_notice_minutes,
                    'daysAhead' => $doctor->days_ahead,
                    'dailyLimit' => $doctor->daily_limit,
                ],
                'dateHours' => $doctor->dateHours->groupBy(fn ($row): string => $row->date->toDateString())->map(fn ($rows, string $date): array => [
                    'date' => $date,
                    'ranges' => $rows->map(fn ($row): array => ['start' => $row->starts_at, 'end' => $row->ends_at])->values()->all(),
                ])->values()->all(),
                'timeOff' => $doctor->timeOff->map(function (TimeOff $off) use ($shop): array {
                    $from = ClinicTime::local($shop, $off->starts_at)->locale(app()->getLocale());
                    $to = ClinicTime::local($shop, $off->ends_at->copy()->subSecond())->locale(app()->getLocale());

                    return [
                        'id' => $off->id,
                        'label' => $from->isSameDay($to) ? $from->translatedFormat('j F') : $from->translatedFormat('j F').' – '.$to->translatedFormat('j F'),
                        'reasonLabel' => __($off->reason->label()),
                        'note' => $off->note,
                    ];
                })->values()->all(),
            ],
            'clinic' => [
                'hours' => $rules->hours,
                'slotStep' => $rules->slotStep,
                'buffer' => $rules->buffer,
                'minNotice' => $rules->minNoticeMinutes,
                'daysAhead' => $rules->daysAhead,
            ],
            'shortestServiceMinutes' => $shortest,
            'canSetPrices' => $this->currentShop->isOwner() || $request->user()->can('update', $doctor),
            'clinicServices' => Service::query()->where('is_active', true)->orderByRaw('category is null')->orderBy('category')->orderBy('name')->get()->map(fn (Service $service): array => [
                'id' => $service->id,
                'name' => $service->name,
                'category' => $service->category,
                'price' => $service->currentPrice(),
                'onSale' => $service->isOnSale(),
                'priceFrom' => $service->price_from,
                'duration' => $service->duration_minutes,
            ])->values()->all(),
            'doctorServices' => $doctor->services->where('is_active', true)->map(fn (Service $service): array => [
                'id' => $service->id,
                'name' => $service->name,
                'duration' => $doctor->durationFor($service),
                'price' => $doctor->priceFor($service),
                'priceFrom' => $service->price_from,
                'note' => $doctor->noteFor($service),
                'ownPrice' => $service->pivot->price,
                'ownDuration' => $service->pivot->duration_minutes,
            ])->values()->all(),
            'options' => ['slotSteps' => BookingRules::SLOT_STEPS, 'maxDaysAhead' => BookingRules::MAX_DAYS_AHEAD, 'maxIntervals' => ScheduleIntervals::MAX_PER_DAY],
            'today' => ClinicTime::today($shop),
            // The owner can switch between doctors.
            'doctors' => $request->user()->can('viewAny', Doctor::class) ? Doctor::query()->where('is_active', true)->orderBy('position')->orderBy('id')->get(['id', 'name'])->all() : [],
        ]);
    }

    public function update(SaveScheduleRequest $request, Doctor $doctor, DoctorScheduleSaver $saver): RedirectResponse
    {
        $saver->saveWeek(
            $doctor,
            $request->boolean('uses_clinic_hours'),
            array_values((array) $request->validated('hours')),
            $request->preferences(),
            $request->user(),
            $request->boolean('confirm'),
        );

        Inertia::flash('success', __('Schedule saved.'));

        return back();
    }

    /**
     * "My services": which of the clinic's services the doctor does, with their own time and note (a price only from the owner or front desk).
     */
    public function services(SaveDoctorServicesRequest $request, Doctor $doctor, DoctorScheduleSaver $saver): RedirectResponse
    {
        $saver->saveServices($doctor, $request->links(), $request->user(), $request->boolean('confirm'));

        $orphans = Service::query()->where('is_active', true)->whereDoesntHave('doctors', fn ($query) => $query->where('is_active', true))->count();

        Inertia::flash('success', __('Services saved.'));

        if ($orphans > 0) {
            Inertia::flash('error', Terms::current()->t('No doctor does some services now, so patients cannot book them.'));
        }

        return back();
    }

    /**
     * Takes patient bookings on or off for the doctor. Visits already booked stay.
     */
    public function bookings(Request $request, Doctor $doctor): RedirectResponse
    {
        Gate::authorize('manageSchedule', $doctor);

        $doctor->update(['accepts_bookings' => (bool) $request->validate(['accepts_bookings' => ['required', 'boolean']])['accepts_bookings']]);
        Inertia::flash('success', __('Saved.'));

        return back();
    }

    public function storeException(SaveScheduleRequest $request, Doctor $doctor, DoctorScheduleSaver $saver): RedirectResponse
    {
        $saver->saveDate($doctor, $request->validated('date'), array_values((array) $request->validated('ranges')), $request->user(), $request->boolean('confirm'));

        Inertia::flash('success', __('Schedule saved.'));

        return back();
    }
}
