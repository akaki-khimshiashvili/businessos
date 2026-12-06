<?php

namespace App\Http\Requests\Concerns;

use App\Services\Auth\PhoneNormalizer;

/**
 * Lowercases emails and turns mobile numbers into E.164 (+9955XXXXXXXX for Georgia) before validation,
 * so uniqueness checks compare like with like.
 */
trait NormalizesContactFields
{
    /**
     * @param  list<string>  $emailFields
     * @param  list<string>  $phoneFields
     * @param  string|null  $country  The country the numbers are from; the current shop's when null.
     */
    protected function normalizeContactFields(array $emailFields = ['email'], array $phoneFields = ['phone'], ?string $country = null): void
    {
        $normalized = [];

        foreach ($emailFields as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $normalized[$field] = mb_strtolower(trim($value));
            }
        }

        foreach ($phoneFields as $field) {
            $value = $this->input($field);

            if (is_string($value) && trim($value) !== '') {
                $normalized[$field] = PhoneNormalizer::normalizeMobile($value, $country) ?? $value;
            }
        }

        $this->merge($normalized);
    }
}
