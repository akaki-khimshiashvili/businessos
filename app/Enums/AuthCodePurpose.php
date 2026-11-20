<?php

namespace App\Enums;

enum AuthCodePurpose: string
{
    case VerifyEmail = 'verify_email';
    case Login = 'login';
}
