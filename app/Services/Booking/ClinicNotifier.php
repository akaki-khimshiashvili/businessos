<?php

namespace App\Services\Booking;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\ShopRole;
use App\Mail\PatientAppointmentMail;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\User;
use App\Notifications\AppointmentNotification;
use App\Services\Sms\AppointmentSms;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * Who hears what in a clinic: a doctor about their own visits, the owner and reception about what needs them. Nobody is
 * told what they did themselves.
 */
class ClinicNotifier
{
    public function __construct(private CurrentShop $currentShop, private AppointmentSms $sms) {}

    public function booked(Appointment $appointment, ?User $actor, bool $texted = true): void
    {
        $this->toDoctor($appointment->doctor_id, $appointment, 'new', $actor);

        match ($appointment->source) {
            AppointmentSource::Assistant => $this->toTeam($this->notification($appointment, 'ai_booking'), $actor),
            AppointmentSource::Online => $this->toTeam($this->notification($appointment, $appointment->status === AppointmentStatus::Pending ? 'online_pending' : 'online_booking'), $actor),
            default => null,
        };

        $this->patientTold($appointment, $appointment->status === AppointmentStatus::Pending ? 'received' : 'confirmed', $texted);
    }

    /**
     * The owner and reception hear that a patient changed their own visit on the booking page.
     *
     * @param  string  $event  patient_cancelled|patient_moved
     */
    public function patientChanged(Appointment $appointment, string $event): void
    {
        $this->toDoctor($appointment->doctor_id, $appointment, $event === 'patient_cancelled' ? 'cancelled' : 'moved', null);
        $this->toTeam($this->notification($appointment, $event), null);
    }

    /**
     * Tells the patient: a text message to a Georgian mobile number (any source, when the owner switched it on) and an
     * email to a patient who booked online and gave one. Never fails the booking: a problem is only logged.
     *
     * @param  string  $kind  One of PatientAppointmentMail::KINDS
     * @param  bool  $texted  False when a text message already went out for this (the verification code)
     */
    public function patientTold(Appointment $appointment, string $kind, bool $texted = true): void
    {
        if ($texted) {
            $this->sms->told($appointment, $kind);
        }

        if ($appointment->source !== AppointmentSource::Online || $appointment->patient_email === null) {
            return;
        }

        $shop = $this->currentShop->get();
        $link = $shop->booking_page_enabled && $shop->booking_slug !== null && $appointment->idempotency_key !== null
            ? route('book.visit', [$shop->booking_slug, PublicBooking::tokenFor($shop->id, $appointment->idempotency_key)])
            : null;

        try {
            Mail::to($appointment->patient_email)->locale($appointment->patient_locale ?? config('app.locale'))->queue(new PatientAppointmentMail(
                $kind,
                $shop->name,
                $shop->phone,
                $shop->address,
                $appointment->patient_name,
                $appointment->service_name,
                Doctor::query()->find($appointment->doctor_id)?->name,
                ClinicTime::local($shop, $appointment->starts_at)->toIso8601String(),
                $link,
                $shop->isAppointments(),
            ));
        } catch (\Throwable $exception) {
            report($exception);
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
        $this->assistantBookingCancelledSoon($appointment, $actor);
    }

    /**
     * A gentle signal: a visit the assistant booked was cancelled soon after (it may have been booked wrongly). The team
     * is told at most once a day per shop, so a busy day never turns into a stream.
     */
    private function assistantBookingCancelledSoon(Appointment $appointment, ?User $actor): void
    {
        if ($appointment->source !== AppointmentSource::Assistant || ! AssistantBookingReport::cancelledWithin($appointment, AssistantBookingReport::SOON_HOURS)) {
            return;
        }

        $shop = $this->currentShop->get();
        $key = 'assistant-booking-cancelled-soon:'.$shop->id.':'.ClinicTime::today($shop);

        if (! Cache::add($key, true, now()->addHours(26))) {
            return;
        }

        $this->toTeam($this->notification($appointment, 'ai_booking_cancelled_soon'), $actor);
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
