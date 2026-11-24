<?php

namespace App\Services\Channels;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Meta's Graph API refused a call. The message is Meta's own (it explains expired tokens, missing permissions, the 24-hour window).
 */
class MetaApiException extends RuntimeException
{
    public static function fromResponse(Response $response, string $action): self
    {
        $message = $response->json('error.message') ?? $response->json('error_message') ?? $response->body();
        // Meta reports an expired or revoked login as error code 190 (often with HTTP 400): treat it as "unauthorised".
        $status = (int) $response->json('error.code') === 190 ? 401 : $response->status();

        return new self("Meta refused to {$action}: ".mb_strimwidth((string) $message, 0, 200, '…'), $status);
    }

    public function isExpiredLogin(): bool
    {
        return $this->getCode() === 401;
    }
}
