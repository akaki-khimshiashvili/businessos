<?php

namespace App\Enums;

enum LoginOutcome
{
    case Success;
    case InvalidCredentials;
    case Locked;
}
