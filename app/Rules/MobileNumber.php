<?php

namespace App\Rules;

use App\Services\Auth\PhoneNormalizer;
use App\Support\Countries;
use App\Support\Tenancy\CurrentShop;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A mobile number for the given country (the current shop's when null): a Georgian mobile for Georgia,
 * a national or international "+..." number elsewhere.
 */
class MobileNumber implements ValidationRule
{
    public function __construct(private ?string $country = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $country = strtoupper($this->country ?? app(CurrentShop::class)->get()?->country ?? Countries::GEORGIA);

        if (is_string($value) && PhoneNormalizer::normalizeMobile($value, $country) !== null) {
            return;
        }

        if ($country === Countries::GEORGIA) {
            $fail(__('Enter a Georgian mobile number, for example 555 12 34 56.'));

            return;
        }

        $fail(__('Enter a mobile number, for example :example.', ['example' => '+'.Countries::callingCode($country).' …']));
    }
}
