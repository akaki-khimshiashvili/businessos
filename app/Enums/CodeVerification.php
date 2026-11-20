<?php

namespace App\Enums;

enum CodeVerification
{
    case Valid;
    case Invalid;
    case Expired;
    case TooManyAttempts;
    case Missing;
}
