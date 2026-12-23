<?php

namespace App\Enums;

enum AppointmentStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Arrived = 'arrived';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';

    /**
     * Statuses that keep the doctor's time taken.
     *
     * @return list<self>
     */
    public static function active(): array
    {
        return [self::Pending, self::Confirmed, self::Arrived, self::Completed];
    }

    /**
     * Still to happen: the ones a change of schedule can spoil, and that count as "upcoming" for a patient.
     *
     * @return list<self>
     */
    public static function upcoming(): array
    {
        return [self::Pending, self::Confirmed];
    }

    public function takesTime(): bool
    {
        return in_array($this, self::active(), true);
    }

    /**
     * @return list<self>
     */
    public function transitions(): array
    {
        return match ($this) {
            self::Pending => [self::Confirmed, self::Arrived, self::Completed, self::NoShow, self::Cancelled],
            self::Confirmed => [self::Arrived, self::Completed, self::NoShow, self::Cancelled],
            self::Arrived => [self::Completed, self::Confirmed, self::NoShow, self::Cancelled],
            self::Completed => [self::NoShow, self::Arrived],
            self::NoShow => [self::Arrived, self::Completed, self::Confirmed],
            self::Cancelled => [self::Confirmed],
        };
    }

    public function canBecome(self $status): bool
    {
        return in_array($status, $this->transitions(), true);
    }

    /**
     * What a doctor may set on their own visits: arrived, completed, no-show, and back again after a wrong tap.
     */
    public function doctorMaySet(self $status): bool
    {
        $allowed = $this === self::Pending
            ? [self::Arrived, self::Completed, self::NoShow]
            : [self::Arrived, self::Completed, self::NoShow, self::Confirmed];

        return $this !== self::Cancelled && $this->canBecome($status) && in_array($status, $allowed, true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for confirmation',
            self::Confirmed => 'Confirmed',
            self::Arrived => 'Arrived',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
            self::NoShow => 'Did not come',
        };
    }
}
