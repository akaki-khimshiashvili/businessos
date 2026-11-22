<?php

namespace App\Enums;

/**
 * Where a person is with the shop. A lead wrote in (asked about size, price, delivery…) but has not bought yet.
 */
enum CustomerStage: string
{
    case Lead = 'lead';
    case Customer = 'customer';
}
