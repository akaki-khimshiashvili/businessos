<?php

namespace App\Http\Controllers\Clinic;

use App\Enums\ShopRole;
use App\Enums\TimeOffReason;
use App\Http\Controllers\Controller;
use App\Http\Requests\Clinic\StoreTimeOffRequest;
use App\Models\Doctor;
use App\Models\TimeOff;
use App\Services\Booking\ClinicNotifier;
use App\Services\Booking\ReassignmentPlanner;
use App\Services\Booking\ScheduleReview;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class TimeOffController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private ScheduleReview $review) {}

    public function store(StoreTimeOffRequest $request, ClinicNotifier $notifier, ReassignmentPlanner $planner): RedirectResponse
    {
        $off = TimeOff::create([
            'doctor_id' => $request->filled('doctor_id') ? $request->integer('doctor_id') : null,
            'reason' => $request->validated('reason'),
            'note' => $request->validated('note'),
            'starts_at' => $request->startsAt(),
            'ends_at' => $request->endsAt(),
            'created_by' => $request->user()->id,
        ]);
        $sick = $off->reason === TimeOffReason::Sick && $off->doctor_id !== null;
        $auto = $sick && BookingRules::for($this->currentShop->get())->sickPolicy === 'auto_same_time';

        if ($sick) {
            $notifier->sick(Doctor::query()->findOrFail($off->doctor_id), $request->startsAt(), $request->user());
        }

        $flagged = $this->review->run($request->user(), notify: ! $auto);
        $moved = 0;

        if ($auto) {
            $moved = $planner->moveSameTime($off->doctor_id, $request->user());

            if ($flagged > $moved) {
                $notifier->attention($flagged - $moved, $request->user());
            }
        }

        Inertia::flash('success', match (true) {
            $moved > 0 => trans_choice('{1} Time off saved. 1 appointment moved to another doctor.|[2,*] Time off saved. :count appointments moved to another doctor.', $moved, ['count' => $moved]),
            $flagged > 0 => trans_choice('{1} Time off saved. 1 appointment needs attention.|[2,*] Time off saved. :count appointments need attention.', $flagged, ['count' => $flagged]),
            default => __('Time off saved.'),
        });

        // Visits are left without their doctor: whoever can move them lands on the plan right away.
        if ($flagged > $moved && $this->currentShop->role() !== ShopRole::Doctor) {
            return redirect()->route('calendar.index', ['reassign' => $off->doctor_id ?? 'all']);
        }

        return back();
    }

    public function destroy(Request $request, TimeOff $timeOff): RedirectResponse
    {
        Gate::authorize('delete', $timeOff);

        $timeOff->delete();
        $this->review->run($request->user());
        Inertia::flash('success', __('Time off removed.'));

        return back();
    }
}
