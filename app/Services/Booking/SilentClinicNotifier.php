<?php

namespace App\Services\Booking;

use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Tells nobody anything. Used while the owner tests their AI assistant: a visit it "books" there is rolled back, so no
 * doctor or receptionist must hear about it.
 */
class SilentClinicNotifier extends ClinicNotifier
{
    public function booked(Appointment $appointment, ?User $actor, bool $texted = true): void {}

    public function moved(Appointment $appointment, int $oldDoctorId, CarbonImmutable $oldStart, ?User $actor): void {}

    public function cancelled(Appointment $appointment, ?User $actor): void {}

    public function patientTold(Appointment $appointment, string $kind, bool $texted = true): void {}

    public function sick(Doctor $doctor, CarbonImmutable $from, ?User $actor): void {}

    public function attention(int $count, ?User $actor): void {}
}
