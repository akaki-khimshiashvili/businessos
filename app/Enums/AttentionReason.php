<?php

namespace App\Enums;

/**
 * Why a coming appointment no longer fits the schedule (see ScheduleReview).
 */
enum AttentionReason: string
{
    case DoctorOff = 'doctor_off';
    case ClinicClosed = 'clinic_closed';
    case OutsideHours = 'outside_hours';
    case DoctorInactive = 'doctor_inactive';
    case ServiceNotOffered = 'service_not_offered';

    public function label(): string
    {
        return match ($this) {
            self::DoctorOff => 'The doctor is away',
            self::ClinicClosed => 'The clinic is closed',
            self::OutsideHours => 'Outside working hours',
            self::DoctorInactive => 'The doctor no longer works here',
            self::ServiceNotOffered => 'The doctor no longer does this service',
        };
    }
}
