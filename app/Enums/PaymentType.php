<?php

namespace App\Enums;

enum PaymentType: string
{
    /** Cash on delivery: the courier collects and later pays the shop. */
    case Cod = 'cod';
    case PrepaidLink = 'prepaid_link';
    case BankTransfer = 'bank_transfer';
    case Cash = 'cash';
}
