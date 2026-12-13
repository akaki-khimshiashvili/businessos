<?php

namespace App\Http\Controllers\Clinic;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clinic\SaveBookingSettingsRequest;
use App\Models\TimeOff;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\ScheduleReview;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * How the clinic takes bookings, its opening hours and holidays.
 */
class BookingSettingsController extends Controller
{
    public function __construct(private CurrentShop $currentShop) {}

    public function edit(): Response
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        $rules = BookingRules::for($shop);

        return Inertia::render('Booking/Settings', [
            'rules' => $rules->toArray(),
            'today' => ClinicTime::today($shop),
            'holidays' => TimeOff::query()->whereNull('doctor_id')->where('ends_at', '>', now())->orderBy('starts_at')->get()
                ->map(function (TimeOff $off) use ($shop): array {
                    $from = ClinicTime::local($shop, $off->starts_at)->locale(app()->getLocale());
                    // The end is exclusive: whole days end at the next midnight.
                    $to = ClinicTime::local($shop, $off->ends_at->copy()->subSecond())->locale(app()->getLocale());

                    return [
                        'id' => $off->id,
                        'fromDate' => $from->toDateString(),
                        'toDate' => $to->toDateString(),
                        'label' => $from->isSameDay($to) ? $from->translatedFormat('j F') : $from->translatedFormat('j F').' – '.$to->translatedFormat('j F'),
                        'reason' => $off->reason->value,
                        'reasonLabel' => __($off->reason->label()),
                        'note' => $off->note,
                    ];
                }),
            'options' => [
                'slotSteps' => BookingRules::SLOT_STEPS,
                'confirmations' => BookingRules::CONFIRMATIONS,
                'assignments' => BookingRules::ASSIGNMENTS,
                'sickPolicies' => BookingRules::SICK_POLICIES,
                'maxDaysAhead' => BookingRules::MAX_DAYS_AHEAD,
            ],
        ]);
    }

    public function update(SaveBookingSettingsRequest $request, ScheduleReview $review): RedirectResponse
    {
        BookingRules::save($this->currentShop->get(), $request->validated());
        $review->run($request->user());
        Inertia::flash('success', __('Booking settings saved.'));

        return back();
    }
}
