<?php

namespace App\Services\Billing;

use RuntimeException;
use Throwable;

/**
 * Flitt could not be reached, refused a request, or sent something we cannot trust.
 */
class FlittException extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = '', ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
