<?php

namespace App\Enums\Billing;

/**
 * What a Flitt payment pays for.
 */
enum ChargeKind: string
{
    /** The owner chose a plan and paid at the checkout page (starts a new period). */
    case Subscription = 'subscription';

    /** The next period, charged automatically from the saved card. */
    case Renewal = 'renewal';

    /** A pack of extra AI replies. */
    case TopUp = 'top_up';

    /** Saving a card for renewals: a small hold that Flitt releases by itself. Not a purchase. */
    case Card = 'card';
}
