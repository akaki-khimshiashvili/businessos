<?php

namespace App\Http\Controllers\Clinic;

use App\Enums\ShopRole;
use App\Enums\StaffPermission;
use App\Exceptions\BookingRefused;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Service;
use App\Rules\NoMarkup;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\SlotHolds;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Reserves a time while someone on the team talks it over with a patient.
 */
class SlotHoldController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private SlotHolds $holds) {}

    public function store(Request $request): JsonResponse
    {
        return $this->hold($request, reserve: false);
    }

    /**
     * Keeps the time for a patient for a while with no form open.
     */
    public function reserve(Request $request): JsonResponse
    {
        return $this->hold($request, reserve: true);
    }

    private function hold(Request $request, bool $reserve): JsonResponse
    {
        Gate::authorize('create', Appointment::class);

        $data = $request->validate([
            'ref' => [$reserve ? 'nullable' : 'required', 'string', 'max:40'],
            'doctor_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'service_id' => ['nullable', 'integer'],
            'duration_minutes' => ['nullable', 'integer', 'min:5', 'max:480'],
            'appointment_id' => ['nullable', 'integer'],
            'label' => ['nullable', 'string', new NoMarkup, 'max:80'],
        ]);
        $shop = $this->currentShop->get();
        $doctor = Doctor::query()->findOrFail($data['doctor_id']);
        $service = isset($data['service_id']) ? Service::query()->find($data['service_id']) : null;
        $appointment = isset($data['appointment_id']) ? Appointment::query()->find($data['appointment_id']) : null;

        // A doctor holds times on their own calendar, or a colleague's only with the right to hand visits over, and
        // moves only their own visits: a hold is also an answer to "is this time free?".
        if ($this->currentShop->role() === ShopRole::Doctor) {
            abort_unless($this->currentShop->allows(StaffPermission::Handover) || $doctor->user_id === $request->user()->id, 403);
        }

        if ($appointment !== null) {
            Gate::authorize('update', $appointment);
        }

        // A visit being moved keeps its own service and length unless told otherwise.
        $service ??= $appointment?->service;
        $minutes = (int) ($data['duration_minutes'] ?? $appointment?->durationMinutes() ?? ($service !== null ? $doctor->durationFor($service) : 30));
        $start = ClinicTime::at($shop, $data['date'], $data['time']);

        try {
            $hold = $reserve
                ? $this->holds->reserve($shop, $request->user(), $doctor->id, $start, $minutes, $appointment?->id, $service, filled($data['label'] ?? null) ? trim($data['label']) : null)
                : $this->holds->place($shop, $request->user(), $data['ref'], $doctor->id, $start, $minutes, $appointment?->id, $service);
        } catch (BookingRefused $refused) {
            return response()->json(['reason' => $refused->reason, 'message' => $refused->getMessage()], 409);
        }

        return response()->json(['ref' => $hold->ref, 'expiresAt' => $hold->expires_at->toIso8601String()]);
    }

    public function destroy(Request $request): JsonResponse
    {
        Gate::authorize('create', Appointment::class);

        $this->holds->release($this->currentShop->get(), $request->user(), $request->validate(['ref' => ['required', 'string', 'max:40']])['ref']);

        return response()->json(['ok' => true]);
    }
}
