<?php

namespace App\Services\Sms;

/**
 * What the provider said about one send.
 */
final readonly class SmsResult
{
    public function __construct(public bool $accepted, public ?string $providerId = null, public ?string $error = null) {}

    public static function accepted(?string $providerId): self
    {
        return new self(true, $providerId);
    }

    public static function failed(string $error): self
    {
        return new self(false, null, $error);
    }
}
