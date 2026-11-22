<?php

namespace App\Enums;

/**
 * Open chats still need a reply or action; done ones are archived out of the way.
 */
enum ChatStatus: string
{
    case Open = 'open';
    case Done = 'done';
}
