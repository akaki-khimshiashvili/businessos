<?php

namespace App\Enums;

enum Courier: string
{
    case Trackings = 'trackings';
    case Manual = 'manual';
    case Other = 'other';
}
