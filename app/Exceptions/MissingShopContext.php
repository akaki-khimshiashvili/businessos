<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when shop-owned data is touched without a current shop.
 * Failing closed is deliberate: an unscoped query must never silently return every shop's rows.
 */
class MissingShopContext extends RuntimeException
{
    public static function forModel(string $model): self
    {
        return new self("No current shop is set; refusing to query or create [{$model}] without tenant scope.");
    }
}
