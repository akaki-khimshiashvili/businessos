<?php

namespace App\Enums;

enum ShopRole: string
{
    case Owner = 'owner';
    case Staff = 'staff';
    /** A clinic's doctor: only their own calendar and appointments (see EnsureShopMember). */
    case Doctor = 'doctor';
}
