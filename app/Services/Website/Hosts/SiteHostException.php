<?php

namespace App\Services\Website\Hosts;

use RuntimeException;

/**
 * A host refused or failed. The message is shown to the owner (translated), so it says what to do in plain words.
 */
class SiteHostException extends RuntimeException
{
    private const NAME_TAKEN = 409;

    public static function nameTaken(): self
    {
        return new self(__('This address is taken. Try another name.'), self::NAME_TAKEN);
    }

    /**
     * The host refused the name because someone else has it (another name may work; the host itself is fine).
     */
    public function isNameTaken(): bool
    {
        return $this->getCode() === self::NAME_TAKEN;
    }

    public static function unavailable(?string $detail = null): self
    {
        return new self(__('The hosting service did not answer. Try again in a few minutes.'), previous: $detail !== null ? new RuntimeException($detail) : null);
    }
}
