<?php

namespace App\Enums;

/**
 * Something that happened with a person who wrote in, as their history shows it.
 */
enum CustomerEventType: string
{
    /** They were saved for the first time. */
    case Joined = 'joined';

    case Warm = 'warm';

    case Hot = 'hot';

    /** Lost interest: went silent or said no. */
    case Cold = 'cold';

    /** Someone from the team said they are not a lead. */
    case NotALead = 'not_a_lead';

    case Client = 'client';

    case BackToLead = 'back_to_lead';

    case Blacklisted = 'blacklisted';

    case Unblacklisted = 'unblacklisted';

    public static function fromLevel(LeadLevel $level): self
    {
        return match ($level) {
            LeadLevel::Hot => self::Hot,
            LeadLevel::Warm => self::Warm,
            LeadLevel::Cold => self::Cold,
            default => self::NotALead,
        };
    }

    /**
     * English label for the team (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::Joined => 'Saved for the first time',
            self::Warm => 'Warm lead',
            self::Hot => 'Hot lead',
            self::Cold => 'Cold lead',
            self::NotALead => 'Marked as not a lead',
            self::Client => 'Became a client',
            self::BackToLead => 'Moved back to leads',
            self::Blacklisted => 'Added to the blacklist',
            self::Unblacklisted => 'Removed from the blacklist',
        };
    }
}
