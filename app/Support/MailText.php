<?php

namespace App\Support;

/**
 * Text that a customer typed, made safe to put inside a markdown mail: markdown characters lose their meaning, so a
 * name like "[Verify your card](//evil.shop)" is shown as it was typed instead of becoming a link. HTML characters
 * are left to Blade's own escaping.
 */
class MailText
{
    public static function escape(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        $text = str_replace(["\r\n", "\r", "\n"], ' ', $text);

        return (string) preg_replace('/([\\\\`*_\[\]()#|~!{}])/', '\\\\$1', $text);
    }
}
