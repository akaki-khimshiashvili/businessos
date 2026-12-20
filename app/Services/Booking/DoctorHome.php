<?php

namespace App\Services\Booking;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Shop;
use Illuminate\Support\Collection;

/**
 * What a doctor's home screen shows: today's visits with the next one picked out, how many are left, and tomorrow.
 */
class DoctorHome
{
    public function __construct(private AppointmentPresenter $presenter) {}

    /**
     * @return array{date: string, hour: int, doctorName: string, visits: list<array<string, mixed>>, nextId: int|null, left: int, done: int, tomorrow: int, following: array{date: string, time: string, patientName: string}|null}
     */
    public function for(Shop $shop, Doctor $doctor): array
    {
        $today = ClinicTime::today($shop);
        $tomorrow = ClinicTime::addDays($today, 1);
        $dayStart = ClinicTime::at($shop, $today);
        $dayEnd = ClinicTime::at($shop, $tomorrow);

        /** @var Collection<int, Appointment> $visits */
        $visits = Appointment::query()
            ->with('originalDoctor:id,name')
            ->where('doctor_id', $doctor->id)
            ->where('status', '!=', AppointmentStatus::Cancelled)
            ->where('starts_at', '>=', $dayStart)
            ->where('starts_at', '<', $dayEnd)
            ->orderBy('starts_at')
            ->get();

        $finished = [AppointmentStatus::Completed, AppointmentStatus::NoShow];
        $open = $visits->reject(fn (Appointment $visit): bool => in_array($visit->status, $finished, true));
        // The one to get ready for: the first visit still to happen (or under way).
        $next = $open->first(fn (Appointment $visit): bool => $visit->ends_at->isFuture());

        $following = $visits->isEmpty() || $open->isEmpty()
            ? Appointment::query()
                ->where('doctor_id', $doctor->id)
                ->whereIn('status', AppointmentStatus::upcoming())
                ->where('starts_at', '>=', $dayEnd)
                ->orderBy('starts_at')
                ->first()
            : null;

        return [
            'date' => $today,
            'hour' => (int) ClinicTime::local($shop, now())->format('G'),
            'doctorName' => $doctor->name,
            'visits' => $visits->map(fn (Appointment $visit): array => $this->presenter->summary($visit, $shop))->values()->all(),
            'nextId' => $next?->id,
            'left' => $open->filter(fn (Appointment $visit): bool => $visit->ends_at->isFuture())->count(),
            'done' => $visits->filter(fn (Appointment $visit): bool => $visit->status === AppointmentStatus::Completed)->count(),
            'tomorrow' => Appointment::query()
                ->where('doctor_id', $doctor->id)
                ->whereIn('status', AppointmentStatus::upcoming())
                ->where('starts_at', '>=', $dayEnd)
                ->where('starts_at', '<', ClinicTime::at($shop, ClinicTime::addDays($today, 2)))
                ->count(),
            'following' => $following === null ? null : [
                'date' => ClinicTime::date($shop, $following->starts_at),
                'time' => ClinicTime::local($shop, $following->starts_at)->format('H:i'),
                'patientName' => $following->patient_name,
            ],
        ];
    }
}
