<?php

namespace App\Services\Booking;

use App\Enums\AppointmentStatus;
use App\Enums\ShopRole;
use App\Enums\StaffPermission;
use App\Models\Appointment;
use App\Models\Shop;
use App\Models\SmsMessage;
use App\Services\Auth\PhoneNormalizer;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use App\Support\Terms;

/**
 * Appointments as the screens show them. A doctor gets no money, no chat and only their own patients' visits with them,
 * plus (in a clinic) which services the patient had at the clinic so far, for the consultation.
 */
class AppointmentPresenter
{
    public function __construct(private CurrentShop $currentShop, private AppointmentService $appointments, private PatientMessage $messages, private ServiceHistory $services) {}

    /**
     * @param  Appointment  $appointment  With originalDoctor loaded
     * @return array<string, mixed>
     */
    public function summary(Appointment $appointment, Shop $shop): array
    {
        $start = ClinicTime::local($shop, $appointment->starts_at);
        $isDoctor = $this->currentShop->role() === ShopRole::Doctor;

        return [
            'id' => $appointment->id,
            'doctorId' => $appointment->doctor_id,
            'serviceId' => $appointment->service_id,
            'serviceName' => $appointment->service_name,
            'price' => $isDoctor ? null : $appointment->price,
            'patientName' => $appointment->patient_name,
            'patientPhone' => PhoneNormalizer::format($appointment->patient_phone),
            'date' => $start->toDateString(),
            'time' => $start->format('H:i'),
            'endTime' => ClinicTime::local($shop, $appointment->ends_at)->format('H:i'),
            'startsAt' => $start->toIso8601String(),
            'durationMinutes' => $appointment->durationMinutes(),
            'status' => $appointment->status->value,
            'source' => $appointment->source->value,
            'note' => $appointment->note,
            'attention' => $appointment->attention?->value,
            'attentionLabel' => $appointment->attention !== null ? Terms::forShop($shop)->t($appointment->attention->label()) : null,
            'originalDoctorName' => $appointment->originalDoctor?->name,
            'cancelReason' => $appointment->cancel_reason,
            'hasChat' => ! $isDoctor && $appointment->chat_conversation_id !== null,
        ];
    }

    /**
     * Everything the appointment sheet shows.
     *
     * @return array<string, mixed>
     */
    public function detail(Appointment $appointment, Shop $shop): array
    {
        $appointment->load(['originalDoctor', 'doctor', 'customer', 'conversation.channelConnection']);
        $isDoctor = $this->currentShop->role() === ShopRole::Doctor;

        $history = $this->appointments->patientQuery($appointment->customer_id, $appointment->patient_phone)
            ?->whereKeyNot($appointment->id)
            ->when($isDoctor, fn ($query) => $query->where('doctor_id', $appointment->doctor_id));
        $noShows = $history === null ? 0 : (clone $history)->where('status', AppointmentStatus::NoShow)->count();

        $visits = $history?->with('doctor:id,name')->latest('starts_at')->limit(10)->get()->map(function (Appointment $visit) use ($shop): array {
            $start = ClinicTime::local($shop, $visit->starts_at)->locale(app()->getLocale());

            return [
                'id' => $visit->id,
                'date' => $start->toDateString(),
                'label' => $start->translatedFormat('j F Y, H:i'),
                'serviceName' => $visit->service_name,
                'doctorName' => $visit->doctor?->name,
                'status' => $visit->status->value,
                'note' => $visit->note,
            ];
        })->all() ?? [];

        return [
            ...$this->summary($appointment, $shop),
            'doctorName' => $appointment->doctor->name,
            'history' => $visits,
            'services' => $shop->isClinic() ? $this->services->besides($appointment, $shop) : null,
            'noShows' => $noShows,
            'sms' => $isDoctor ? null : $this->sms($appointment, $shop),
            'chatUrl' => (! $isDoctor || $this->currentShop->allows(StaffPermission::Chats)) && $appointment->chat_conversation_id !== null ? route('inbox.show', $appointment->chat_conversation_id) : null,
            'patientUrl' => ! $isDoctor && $shop->isClinic() && $appointment->customer_id !== null && $this->currentShop->allows(StaffPermission::Chats) ? route('patients.show', "p{$appointment->customer_id}") : null,
            'message' => $isDoctor ? null : [
                'text' => $this->messages->text($appointment, $shop),
                'canSend' => $this->currentShop->allows(StaffPermission::Chats) && $appointment->conversation?->canReplyInApp(byPerson: true) === true,
                'tel' => $appointment->patient_phone !== null ? 'tel:'.$appointment->patient_phone : null,
            ],
            'allowedStatuses' => array_values(array_map(
                fn (AppointmentStatus $status): string => $status->value,
                array_filter($appointment->status->transitions(), fn (AppointmentStatus $status): bool => ! $isDoctor || $appointment->status->doctorMaySet($status)),
            )),
            // Reception's: finding another doctor for a visit that needs attention.
            'canEdit' => ! $isDoctor,
            // A doctor's, as the owner switched it for them (Team): change the time, hand over, cancel.
            'canMove' => ! $isDoctor || $this->currentShop->allows(StaffPermission::OwnVisits) || $this->currentShop->allows(StaffPermission::Handover),
            'canCancel' => ! $isDoctor || $this->currentShop->allows(StaffPermission::OwnVisits),
        ];
    }

    /**
     * What became of the text messages to the patient: a state for the line on the sheet (sent, delivered, failed, or why
     * none went: off, number, limit) and each message's own. Null when text messages do not apply to the shop.
     *
     * @return array{state: string, kinds: list<array{kind: string, state: string}>}|null
     */
    private function sms(Appointment $appointment, Shop $shop): ?array
    {
        if (! $shop->isGeorgian()) {
            return null;
        }

        $kinds = $appointment->smsMessages()->orderBy('id')->get()
            ->map(fn (SmsMessage $message): array => ['kind' => $message->kind, 'state' => match ($message->status) {
                'sent' => $message->isDelivered() ? 'delivered' : 'sent',
                'queued', 'sending' => 'sent',
                'failed' => 'failed',
                'skipped_number' => 'number',
                'skipped_cap' => 'limit',
                default => 'off',
            }])
            ->all();

        if ($kinds === []) {
            return BookingRules::for($shop)->smsEnabled ? null : ['state' => 'off', 'kinds' => []];
        }

        return ['state' => end($kinds)['state'], 'kinds' => $kinds];
    }
}
