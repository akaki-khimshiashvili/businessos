<?php

namespace App\Rules;

use App\Services\Auth\PhoneNormalizer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class GeorgianMobile implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || PhoneNormalizer::normalizeMobile($value) === null) {
            $fail(__('Enter a Georgian mobile number, for example 555 12 34 56.'));
        }
    }
}
