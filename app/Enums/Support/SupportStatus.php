<?php

namespace App\Enums\Support;

/**
 * Where a shop's request stands. The shop sees the same states in its own words.
 */
enum SupportStatus: string
{
    /** Not looked at yet. */
    case New = 'new';

    case InProgress = 'in_progress';

    /** Answered, fixed or built. */
    case Done = 'done';

    /** An idea we will not build, or nothing to do. */
    case Declined = 'declined';

    public function isOpen(): bool
    {
        return $this === self::New || $this === self::InProgress;
    }

    /**
     * How the shop sees it (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::New => 'Received',
            self::InProgress => 'We are on it',
            self::Done => 'Completed',
            self::Declined => 'Not planned',
        };
    }
}
