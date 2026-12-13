<?php

namespace App\Enums;

enum AppointmentSource: string
{
    case Staff = 'staff';
    case Assistant = 'assistant';
    case Online = 'online';
}
