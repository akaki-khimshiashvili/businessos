<?php

namespace App\Http\Controllers\Clinic;

use App\Enums\AppointmentStatus;
use App\Enums\StaffPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Clinic\ApplyReassignmentRequest;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Services\Booking\AppointmentPresenter;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\PatientMessage;
use App\Services\Booking\ReassignmentPlanner;
use App\Services\Booking\Slot;
use App\Services\Booking\SlotHolds;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * The plan for appointments that can no longer happen as booked: previewed, then applied for the ones the person picked.
 */
class ReassignmentController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private ReassignmentPlanner $planner, private SlotHolds $holds) {}

    public function preview(Request $request, AppointmentPresenter $presenter, PatientMessage $messages): JsonResponse
    {
        Gate::authorize('create', Appointment::class);

        $shop = $this->currentShop->get();
        $appointments = $request->integer('appointment') > 0
            ? Appointment::query()->with('service')->whereKey($request->integer('appointment'))->whereIn('status', AppointmentStatus::upcoming())->get()->toBase()
            : $this->planner->affected($request->integer('doctor') ?: null);
        $names = Doctor::query()->pluck('name', 'id');

        $items = array_map(function (array $item) use ($shop, $presenter, $messages, $names): array {
            $appointment = $item['appointment'];
            $appointment->load(['originalDoctor', 'doctor', 'conversation.channelConnection']);
            $start = $item['startsAt'] !== null ? ClinicTime::local($shop, $item['startsAt'])->locale(app()->getLocale()) : null;

            return [
                'appointment' => $presenter->summary($appointment, $shop),
                'action' => $item['action'],
                'doctorId' => $item['doctorId'],
                'doctorName' => $item['doctorId'] !== null ? $names->get($item['doctorId']) : null,
                'date' => $start?->toDateString(),
                'time' => $start?->format('H:i'),
                'label' => $start?->translatedFormat('j F, H:i'),
                // Whole days from the patient's own day to the offered one (0: the same day).
                'dayOffset' => $start === null ? null : (int) CarbonImmutable::parse(ClinicTime::date($shop, $appointment->starts_at), 'UTC')->diffInDays(CarbonImmutable::parse($start->toDateString(), 'UTC'), false),
                'doctors' => $this->planner->doctorsFor($appointment),
                'alternatives' => array_map(function (Slot $slot) use ($shop, $names, $appointment): array {
                    $at = ClinicTime::local($shop, $slot->start)->locale(app()->getLocale());

                    return [
                        'doctorId' => $slot->doctorId,
                        'doctorName' => (string) $names->get($slot->doctorId),
                        'date' => $at->toDateString(),
                        'time' => $at->format('H:i'),
                        'label' => $at->translatedFormat('j F, H:i'),
                        'dayOffset' => (int) CarbonImmutable::parse(ClinicTime::date($shop, $appointment->starts_at), 'UTC')->diffInDays(CarbonImmutable::parse($at->toDateString(), 'UTC'), false),
                    ];
                }, $item['alternatives']),
                'message' => [
                    'text' => $messages->text($appointment, $shop),
                    'canSend' => $this->currentShop->allows(StaffPermission::Chats) && $appointment->conversation?->canReplyInApp(byPerson: true) === true,
                    'tel' => $appointment->patient_phone !== null ? 'tel:'.$appointment->patient_phone : null,
                ],
            ];
        }, $this->planner->plan($appointments));

        return response()->json(['items' => $items, 'today' => ClinicTime::today($shop), 'lastDate' => ClinicTime::addDays(ClinicTime::today($shop), BookingRules::STAFF_DAYS_AHEAD), 'timezone' => $shop->timezone()]);
    }

    /**
     * The free times to choose a place by hand from, like the public booking page shows them.
     */
    public function availability(Request $request): JsonResponse
    {
        Gate::authorize('create', Appointment::class);

        $data = $request->validate([
            'appointment' => ['required', 'integer'],
            'doctor_id' => ['nullable', 'integer'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        abort_if(CarbonImmutable::parse($data['from'])->diffInDays(CarbonImmutable::parse($data['to'])) > 62, 422);

        $appointment = Appointment::query()->with('service')->whereKey($data['appointment'])->whereIn('status', AppointmentStatus::upcoming())->firstOrFail();

        return response()->json($this->planner->availability($appointment, $data['doctor_id'] ?? null, $data['from'], $data['to']));
    }

    public function apply(ApplyReassignmentRequest $request): RedirectResponse
    {
        $result = $this->planner->apply($request->items(), $request->user());
        $applied = count($result['applied']);

        foreach ($result['applied'] as $appointmentId) {
            $this->holds->releaseForVisit($this->currentShop->get(), $request->user(), $appointmentId);
        }

        $failed = count($result['failed']);

        Inertia::flash('success', trans_choice('{0} No appointments were moved.|{1} 1 appointment moved.|[2,*] :count appointments moved.', $applied, ['count' => $applied]));

        return $failed > 0
            ? back()->withErrors(['items' => trans_choice('{1} 1 appointment could not be moved: the time is no longer free.|[2,*] :count appointments could not be moved: the time is no longer free.', $failed, ['count' => $failed])])
            : back();
    }
}
