<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A code that was wrong, too late, used up or asked for too often. The message is meant for the patient.
 */
class VerificationRefused extends RuntimeException
{
    /**
     * @param  string  $reason  wrong_code|expired|too_many_attempts|cooldown|too_many_resends|not_waiting, or a BookingRefused reason
     */
    public function __construct(public readonly string $reason, string $message, public readonly int $secondsLeft = 0)
    {
        parent::__construct($message);
    }
}
