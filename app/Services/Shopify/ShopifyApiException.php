<?php

namespace App\Services\Shopify;

use RuntimeException;

/**
 * Shopify refused a call (or could not be reached). A 401 means the token was revoked: the app was removed from the store.
 */
class ShopifyApiException extends RuntimeException
{
    public function isUnauthorized(): bool
    {
        return $this->getCode() === 401;
    }
}
