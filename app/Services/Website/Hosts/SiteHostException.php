<?php

namespace App\Services\Website\Hosts;

use RuntimeException;

/**
 * A host refused or failed. The message is shown to the owner (translated), so it says what to do in plain words.
 */
class SiteHostException extends RuntimeException
{
    public static function nameTaken(): self
    {
        return new self(__('This address is taken. Try another name.'));
    }

    public static function unavailable(?string $detail = null): self
    {
        return new self(__('The hosting service did not answer. Try again in a few minutes.'), previous: $detail !== null ? new RuntimeException($detail) : null);
    }
}
