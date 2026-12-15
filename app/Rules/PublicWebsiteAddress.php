<?php

namespace App\Rules;

use App\Support\Net\PublicUrlGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A website address the server may read: http(s) on a public host (see PublicUrlGuard). Empty passes: it removes the address.
 */
class PublicWebsiteAddress implements ValidationRule
{
    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        if (app(PublicUrlGuard::class)->normalize($value) === null) {
            $fail(__('Enter your website address, like https://example.com.'));
        }
    }
}
