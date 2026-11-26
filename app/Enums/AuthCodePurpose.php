<?php

namespace App\Enums;

enum AuthCodePurpose: string
{
    case VerifyEmail = 'verify_email';
    case Login = 'login';

    /** Every sign-in to the admin console, on top of the password. */
    case AdminLogin = 'admin_login';
}
