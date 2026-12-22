<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Plain single-line text for names, titles and labels: no angle brackets, no markup, no control characters
 * (newlines, tabs and the Unicode line/paragraph separators included).
 */
class NoMarkup implements ValidationRule
{
    public static function isPlain(string $value): bool
    {
        return ! str_contains($value, '<')
            && ! str_contains($value, '>')
            && preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $value) !== 1
            && strip_tags($value) === $value;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value) || ! self::isPlain($value)) {
            $fail(__('Please use plain text, without < > or code.'));
        }
    }
}
