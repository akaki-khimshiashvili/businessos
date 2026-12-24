<?php

namespace App\Enums;

/**
 * What a clinic's patient said about the AI assistant reading their messages.
 */
enum ConsentAnswer: string
{
    case Granted = 'granted';
    case Declined = 'declined';

    /** Agreed before, and took it back. */
    case Withdrawn = 'withdrawn';

    /** Said they are under 18: only a parent could agree, so AI stays out of the chat. */
    case Underage = 'underage';

    /**
     * English label for the team (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::Granted => 'Agreed to AI',
            self::Declined => 'Said no to AI',
            self::Withdrawn => 'Took back consent',
            self::Underage => 'Said they are under 18',
        };
    }
}
