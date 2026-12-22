<?php

namespace App\Services\Sms;

use App\Support\Redactor;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sends nothing: writes the message to the log. The default, so development and tests never reach a real phone.
 */
class LogSmsProvider implements SmsProvider
{
    public function send(string $number, string $text): SmsResult
    {
        Log::info('SMS (log driver, not sent)', ['number' => '***'.substr($number, -3), 'text' => preg_replace('#/c/[a-z0-9]+#', '/c/[link]', Redactor::scrub($text))]);

        return SmsResult::accepted('log-'.Str::uuid());
    }

    public function balance(): ?int
    {
        return null;
    }

    public function report(string $providerId): ?string
    {
        return null;
    }
}
