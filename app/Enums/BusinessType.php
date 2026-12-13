<?php

namespace App\Enums;

/**
 * What kind of business an account runs: an online shop (products and orders) or a clinic (services). Not to be confused
 * with ShopType, which is what a shop sells.
 */
enum BusinessType: string
{
    case Shop = 'shop';
    case Clinic = 'clinic';
}
