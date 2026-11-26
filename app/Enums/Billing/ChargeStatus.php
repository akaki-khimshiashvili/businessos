<?php

namespace App\Enums\Billing;

/**
 * A Flitt payment's state. Mirrors Flitt's order_status, plus "pending" for a checkout the owner has not finished.
 */
enum ChargeStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Approved = 'approved';
    case Declined = 'declined';
    case Expired = 'expired';
    case Reversed = 'reversed';

    /**
     * The status for one of Flitt's order_status values ("created" is a checkout not paid yet).
     */
    public static function fromFlitt(string $orderStatus): self
    {
        return match ($orderStatus) {
            'approved' => self::Approved,
            'declined' => self::Declined,
            'expired' => self::Expired,
            'reversed' => self::Reversed,
            'processing' => self::Processing,
            default => self::Pending,
        };
    }

    /**
     * Whether Flitt will not change it any more (apart from a later refund of an approved payment).
     */
    public function isFinal(): bool
    {
        return in_array($this, [self::Approved, self::Declined, self::Expired, self::Reversed], true);
    }
}
