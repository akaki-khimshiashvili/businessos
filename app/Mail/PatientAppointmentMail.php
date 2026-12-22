<?php

namespace App\Mail;

use App\Support\Terms;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * What the clinic tells a patient who booked online and left an email: the request arrived, it is confirmed, or it is
 * cancelled or declined. Carries plain values only (it is queued, outside any clinic's context).
 */
class PatientAppointmentMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public const KINDS = ['received', 'confirmed', 'declined', 'cancelled', 'moved'];

    /**
     * @param  string  $kind  One of KINDS
     * @param  string  $startsAt  ISO 8601 in the clinic's time zone
     */
    public function __construct(
        public string $kind,
        public string $clinicName,
        public ?string $clinicPhone,
        public ?string $clinicAddress,
        public string $patientName,
        public ?string $serviceName,
        public ?string $doctorName,
        public string $startsAt,
        public ?string $manageUrl,
        public bool $appointments = false,
    ) {}

    public function envelope(): Envelope
    {
        $terms = Terms::when($this->appointments);
        $replace = ['clinic' => $this->clinicName];

        if ($this->appointments) {
            return new Envelope(subject: match ($this->kind) {
                'received' => __('Your booking request at :clinic', $replace),
                'confirmed' => __('Your booking at :clinic is confirmed', $replace),
                'declined' => __('Your booking request at :clinic was declined', $replace),
                'moved' => __('Your booking at :clinic was moved', $replace),
                default => __('Your booking at :clinic is cancelled', $replace),
            });
        }

        return new Envelope(subject: match ($this->kind) {
            'received' => $terms->t('Your booking request at :clinic', $replace),
            'confirmed' => $terms->t('Your visit at :clinic is confirmed', $replace),
            'declined' => $terms->t('Your booking request at :clinic was declined', $replace),
            'moved' => $terms->t('Your visit at :clinic was moved', $replace),
            default => $terms->t('Your visit at :clinic is cancelled', $replace),
        });
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.patient-appointment',
            with: [
                'when' => Carbon::parse($this->startsAt)->locale(app()->getLocale())->translatedFormat('j F Y, H:i'),
                'terms' => Terms::when($this->appointments),
            ],
        );
    }
}
