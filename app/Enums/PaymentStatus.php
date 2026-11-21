<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Unpaid = 'unpaid';
    case Paid = 'paid';
    /** The courier took the cash from the buyer but has not paid the shop yet. */
    case CodCollectedByCourier = 'cod_collected_by_courier';
    case CodReceived = 'cod_received';
}
