<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A list of working time ranges ("HH:MM", same day): each ends after it starts and, on one weekday, none overlap.
 */
class WorkingHours implements ValidationRule
{
    public function __construct(private bool $withWeekday = true) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $days = [];

        foreach ((array) $value as $row) {
            $weekday = $this->withWeekday ? ($row['weekday'] ?? null) : 1;

            if (! is_array($row) || ! in_array((int) $weekday, range(1, 7), true) || ! $this->isTime($row['start'] ?? null) || ! $this->isTime($row['end'] ?? null) || $row['end'] <= $row['start']) {
                $fail(__('Check the hours: each range must end after it starts.'));

                return;
            }

            $days[(int) $weekday][] = [$row['start'], $row['end']];
        }

        foreach ($days as $ranges) {
            sort($ranges);

            for ($i = 1; $i < count($ranges); $i++) {
                if ($ranges[$i][0] < $ranges[$i - 1][1]) {
                    $fail(__('Two working time ranges overlap.'));

                    return;
                }
            }
        }
    }

    private function isTime(mixed $value): bool
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1;
    }
}
