<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Rejects passwords found in a bundled list of common passwords (checked locally;
 * the password never leaves the server).
 */
class NotCommonPassword implements ValidationRule
{
    /** @var array<string, true>|null */
    private static ?array $list = null;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        if (isset(self::list()[mb_strtolower($value)])) {
            $fail(__('This password is too common. Choose something harder to guess.'));
        }
    }

    /**
     * @return array<string, true>
     */
    private static function list(): array
    {
        if (self::$list === null) {
            $lines = file(resource_path('data/common-passwords.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            self::$list = array_fill_keys($lines, true);
        }

        return self::$list;
    }
}
