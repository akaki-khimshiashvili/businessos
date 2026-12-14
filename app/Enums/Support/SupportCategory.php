<?php

namespace App\Enums\Support;

/**
 * What a shop is writing about. The owner picks it; the console sorts requests by it.
 */
enum SupportCategory: string
{
    /** "I need help": how do I…, I am stuck. */
    case Help = 'help';

    /** Something does not work as it should. */
    case Bug = 'bug';

    /** An idea for something new in BusinessOS. */
    case Feature = 'feature';

    /** Payments, the plan, AI replies. */
    case Billing = 'billing';

    case Other = 'other';

    /**
     * English label (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::Help => 'I need help',
            self::Bug => 'Something does not work',
            self::Feature => 'An idea for a new feature',
            self::Billing => 'Plan and payments',
            self::Other => 'Something else',
        };
    }
}
