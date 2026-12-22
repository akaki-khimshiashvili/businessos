<?php

namespace App\Support;

use Illuminate\Support\Facades\RateLimiter;

/**
 * A rate limit that is counted before the work it allows, so requests made at the same moment cannot all slip under it.
 */
class AtomicLimit
{
    /**
     * Counts one against the limit; false (and not counted) when it is already used up. A max of 0 means no limit.
     */
    public static function take(string $key, int $max, int $decaySeconds): bool
    {
        if ($max <= 0) {
            return true;
        }

        // tooManyAttempts also starts the count over when its window has ended.
        if (RateLimiter::hit($key, $decaySeconds) > $max && RateLimiter::tooManyAttempts($key, $max)) {
            RateLimiter::decrement($key, $decaySeconds);

            return false;
        }

        return true;
    }

    /**
     * Returns what was taken, when what it was taken for did not happen after all.
     */
    public static function giveBack(string $key, int $max, int $decaySeconds): void
    {
        if ($max > 0) {
            RateLimiter::decrement($key, $decaySeconds);
        }
    }
}
