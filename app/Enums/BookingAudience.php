<?php

namespace App\Enums;

/**
 * Who is booking: patients (the AI assistant, online) are held to the booking rules; the team is not.
 */
enum BookingAudience: string
{
    case Patient = 'patient';
    case Staff = 'staff';
}
