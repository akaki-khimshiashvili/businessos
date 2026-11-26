<?php

namespace App\Enums\Billing;

/**
 * Where a shop's paid plan stands.
 */
enum SubscriptionStatus: string
{
    /** Paid up until current_period_ends_at. */
    case Active = 'active';

    /** The renewal failed and is retried daily. The AI works only until the paid period ends. */
    case PastDue = 'past_due';

    /** Ended: cancelled by the owner, or every renewal attempt failed. The AI assistant stays off until the owner pays. */
    case Expired = 'expired';

    /**
     * Whether the subscription still counts as paying (active, or being retried).
     */
    public function isUsable(): bool
    {
        return $this !== self::Expired;
    }
}
