<?php

namespace App\Enums;

enum PaymentType: string
{
    /** Cash on delivery: the courier collects and later pays the shop. */
    case Cod = 'cod';
    case PrepaidLink = 'prepaid_link';
    case BankTransfer = 'bank_transfer';
    case Cash = 'cash';

    /**
     * English label (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::Cod => 'Cash on delivery',
            self::PrepaidLink => 'Payment link',
            self::BankTransfer => 'Bank transfer',
            self::Cash => 'Cash',
        };
    }
}
