<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Unpaid = 'unpaid';
    case Paid = 'paid';
    /** The courier took the cash from the buyer but has not paid the shop yet. */
    case CodCollectedByCourier = 'cod_collected_by_courier';
    case CodReceived = 'cod_received';

    /**
     * English label (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::Unpaid => 'Not paid',
            self::Paid => 'Paid',
            self::CodCollectedByCourier => 'Cash with the courier',
            self::CodReceived => 'Cash received',
        };
    }

    /**
     * The shop has the money.
     */
    public function isSettled(): bool
    {
        return $this === self::Paid || $this === self::CodReceived;
    }

    /**
     * Statuses that make sense for a payment type: cash on delivery goes through the courier, the rest is simply paid or not.
     *
     * @return list<self>
     */
    public static function for(PaymentType $type): array
    {
        return $type === PaymentType::Cod
            ? [self::Unpaid, self::CodCollectedByCourier, self::CodReceived]
            : [self::Unpaid, self::Paid];
    }
}
