<?php

namespace App\Notifications;

/**
 * Something about a clinic's appointments (see ClinicNotifier). The only shop notification doctors receive.
 */
class AppointmentNotification extends ShopNotification
{
    /**
     * @param  array{event: string, appointmentId?: int, patientName?: string, doctorName?: string|null, at?: string, count?: int}  $data
     */
    public function __construct(int $shopId, private array $data)
    {
        parent::__construct($shopId);
    }

    public function reachesDoctors(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['kind' => 'appointment', ...$this->data];
    }
}
