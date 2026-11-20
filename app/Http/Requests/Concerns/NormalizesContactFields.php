<?php

namespace App\Http\Requests\Concerns;

use App\Services\Auth\PhoneNormalizer;

/**
 * Lowercases emails and turns Georgian mobile numbers into +9955XXXXXXXX before validation,
 * so uniqueness checks compare like with like.
 */
trait NormalizesContactFields
{
    /**
     * @param  list<string>  $emailFields
     * @param  list<string>  $phoneFields
     */
    protected function normalizeContactFields(array $emailFields = ['email'], array $phoneFields = ['phone']): void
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
                $normalized[$field] = PhoneNormalizer::normalizeMobile($value) ?? $value;
            }
        }

        $this->merge($normalized);
    }
}
