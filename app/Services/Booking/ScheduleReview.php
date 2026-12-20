<?php

namespace App\Services\Booking;

use App\Enums\AppointmentStatus;
use App\Enums\AttentionReason;
use App\Models\Appointment;
use App\Models\Shop;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * After any change to hours, time off, doctors or their services: coming appointments that no longer fit are flagged
 * for the team (and unflagged once they fit again). Nothing is ever moved or deleted here.
 */
class ScheduleReview
{
    public function __construct(private CurrentShop $currentShop, private SlotFinder $slots, private ClinicNotifier $notifier, private AppointmentService $appointments) {}

    /**
     * @return int How many were newly flagged
     */
    public function run(?User $actor = null, bool $notify = true): int
    {
        $shop = $this->currentShop->get()->refresh();

        // In the booking's own queue: a visit being booked at this moment is either already saved (and looked at here) or
        // waits until the change is saved (and is refused or accepted by it). None slips between the two.
        return DB::transaction(function () use ($shop, $actor, $notify): int {
            $this->appointments->waitForTurn($shop);

            return $this->review($shop, $actor, $notify);
        });
    }

    private function review(Shop $shop, ?User $actor, bool $notify): int
    {
        $appointments = Appointment::query()
            ->whereIn('status', AppointmentStatus::upcoming())
            ->where('starts_at', '>=', now())
            ->orderBy('starts_at')
            ->get();

        if ($appointments->isEmpty()) {
            return 0;
        }

        $schedule = ClinicSchedule::load($shop, ClinicTime::date($shop, $appointments->first()->starts_at), ClinicTime::date($shop, $appointments->last()->starts_at));
        $flagged = 0;

        foreach ($appointments as $appointment) {
            $reason = $this->reasonFor($schedule, $appointment);

            if ($reason === $appointment->attention) {
                continue;
            }

            $flagged += $appointment->attention === null ? 1 : 0;
            $appointment->update(['attention' => $reason]);
        }

        if ($flagged > 0 && $notify) {
            $this->notifier->attention($flagged, $actor);
        }

        return $flagged;
    }

    /**
     * How many of the doctor's coming appointments do not fit now but were fine before (not flagged yet): what a change
     * just made would flag. Read-only; run it inside the transaction of the change, then roll back if it is not wanted.
     */
    public function newlyAffected(int $doctorId): int
    {
        $shop = $this->currentShop->get()->refresh();
        $appointments = Appointment::query()
            ->where('doctor_id', $doctorId)
            ->whereIn('status', AppointmentStatus::upcoming())
            ->where('starts_at', '>=', now())
            ->whereNull('attention')
            ->orderBy('starts_at')
            ->get();

        if ($appointments->isEmpty()) {
            return 0;
        }

        $schedule = ClinicSchedule::load($shop, ClinicTime::date($shop, $appointments->first()->starts_at), ClinicTime::date($shop, $appointments->last()->starts_at));

        return $appointments->filter(fn (Appointment $appointment): bool => $this->reasonFor($schedule, $appointment) !== null)->count();
    }

    private function reasonFor(ClinicSchedule $schedule, Appointment $appointment): ?AttentionReason
    {
        $doctor = $schedule->doctor($appointment->doctor_id);
        $start = CarbonImmutable::instance($appointment->starts_at);
        $end = CarbonImmutable::instance($appointment->ends_at);

        return match (true) {
            $doctor === null || ! $doctor->is_active => AttentionReason::DoctorInactive,
            $appointment->service_id !== null && ! $doctor->services->contains('id', $appointment->service_id) => AttentionReason::ServiceNotOffered,
            $schedule->clinicClosed($start, $end) => AttentionReason::ClinicClosed,
            $schedule->doctorAway($doctor->id, $start, $end) => AttentionReason::DoctorOff,
            ! $appointment->is_forced && ! $this->slots->insideHours($schedule, $doctor, $start, $end) => AttentionReason::OutsideHours,
            default => null,
        };
    }
}
