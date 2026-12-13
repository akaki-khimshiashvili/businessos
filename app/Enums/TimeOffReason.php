<?php

namespace App\Enums;

enum TimeOffReason: string
{
    case Sick = 'sick';
    case Vacation = 'vacation';
    case Holiday = 'holiday';
    case Training = 'training';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Sick => 'Sick',
            self::Vacation => 'Vacation',
            self::Holiday => 'Holiday',
            self::Training => 'Training',
            self::Other => 'Other',
        };
    }
}
