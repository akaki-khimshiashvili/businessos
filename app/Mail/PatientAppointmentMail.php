<?php

namespace App\Mail;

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
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: match ($this->kind) {
            'received' => __('Your booking request at :clinic', ['clinic' => $this->clinicName]),
            'confirmed' => __('Your visit at :clinic is confirmed', ['clinic' => $this->clinicName]),
            'declined' => __('Your booking request at :clinic was declined', ['clinic' => $this->clinicName]),
            'moved' => __('Your visit at :clinic was moved', ['clinic' => $this->clinicName]),
            default => __('Your visit at :clinic is cancelled', ['clinic' => $this->clinicName]),
        });
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.patient-appointment',
            with: ['when' => Carbon::parse($this->startsAt)->locale(app()->getLocale())->translatedFormat('j F Y, H:i')],
        );
    }
}
