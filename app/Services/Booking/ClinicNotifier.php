<?php

namespace App\Services\Booking;

use App\Enums\AppointmentSource;
use App\Enums\ShopRole;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\User;
use App\Notifications\AppointmentNotification;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

/**
 * Who hears what in a clinic: a doctor about their own visits, the owner and reception about what needs them. Nobody is
 * told what they did themselves.
 */
class ClinicNotifier
{
    public function __construct(private CurrentShop $currentShop) {}

    public function booked(Appointment $appointment, ?User $actor): void
    {
        $this->toDoctor($appointment->doctor_id, $appointment, 'new', $actor);

        if ($appointment->source !== AppointmentSource::Staff) {
            $this->toTeam($this->notification($appointment, 'ai_booking'), $actor);
        }
    }

    public function moved(Appointment $appointment, int $oldDoctorId, CarbonImmutable $oldStart, ?User $actor): void
    {
        if ($oldDoctorId !== $appointment->doctor_id) {
            $this->toDoctor($oldDoctorId, $appointment, 'moved_away', $actor);
            $this->toDoctor($appointment->doctor_id, $appointment, 'new', $actor);
        } elseif (! $oldStart->equalTo($appointment->starts_at)) {
            $this->toDoctor($appointment->doctor_id, $appointment, 'moved', $actor);
        }
    }

    public function cancelled(Appointment $appointment, ?User $actor): void
    {
        $this->toDoctor($appointment->doctor_id, $appointment, 'cancelled', $actor);
    }

    public function sick(Doctor $doctor, CarbonImmutable $from, ?User $actor): void
    {
        $shop = $this->currentShop->get();

        $this->toTeam(new AppointmentNotification($shop->id, [
            'event' => 'doctor_sick',
            'doctorName' => $doctor->name,
            'at' => ClinicTime::local($shop, $from)->toIso8601String(),
        ]), $actor);
    }

    public function attention(int $count, ?User $actor): void
    {
        $this->toTeam(new AppointmentNotification($this->currentShop->id(), ['event' => 'attention', 'count' => $count]), $actor);
    }

    private function notification(Appointment $appointment, string $event): AppointmentNotification
    {
        $shop = $this->currentShop->get();

        return new AppointmentNotification($shop->id, [
            'event' => $event,
            'appointmentId' => $appointment->id,
            'patientName' => $appointment->patient_name,
            'doctorName' => Doctor::query()->find($appointment->doctor_id)?->name,
            'at' => ClinicTime::local($shop, $appointment->starts_at)->toIso8601String(),
        ]);
    }

    private function toDoctor(int $doctorId, Appointment $appointment, string $event, ?User $actor): void
    {
        $user = Doctor::query()->with('user')->find($doctorId)?->user;

        if ($user !== null && $user->id !== $actor?->id && $appointment->ends_at->isFuture()) {
            $user->notify($this->notification($appointment, $event));
        }
    }

    /**
     * The owner and reception.
     */
    private function toTeam(AppointmentNotification $notification, ?User $actor): void
    {
        $shop = $this->currentShop->get();
        $team = $shop->recipients(ShopRole::Owner, $actor?->id)->toBase()->merge($shop->recipients(ShopRole::Staff, $actor?->id));

        Notification::send($team, $notification);
    }
}
