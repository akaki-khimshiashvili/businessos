<?php

namespace App\Enums;

use Carbon\CarbonImmutable;

/**
 * How often a recurring expense is paid.
 */
enum ExpenseFrequency: string
{
    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Yearly = 'yearly';

    /**
     * The payment date after $date. Month-based schedules never overflow: a payment on the 31st falls on the 30th in
     * November and the 28th/29th in February. $anchorDay keeps the original day once longer months come back.
     */
    public function next(CarbonImmutable $date, ?int $anchorDay = null): CarbonImmutable
    {
        $next = match ($this) {
            self::Weekly => $date->addWeek(),
            self::Monthly => $date->addMonthsNoOverflow(1),
            self::Quarterly => $date->addMonthsNoOverflow(3),
            self::Yearly => $date->addYearsNoOverflow(1),
        };

        if ($anchorDay !== null && $this !== self::Weekly) {
            $next = $next->setDay(min($anchorDay, $next->daysInMonth));
        }

        return $next;
    }

    /**
     * Multiply an amount paid at this frequency by this to get its average monthly cost.
     */
    public function monthlyFactor(): float
    {
        return match ($this) {
            self::Weekly => 52 / 12,
            self::Monthly => 1.0,
            self::Quarterly => 1 / 3,
            self::Yearly => 1 / 12,
        };
    }
}
