<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A doctor's own time ranges ("HH:MM" in 5-minute steps, same day): each ends after it starts, a day has a few at most and
 * none of one day overlap or touch (touching ranges are one range). Overnight shifts are refused with their own message.
 */
class ScheduleIntervals implements ValidationRule
{
    public const MAX_PER_DAY = 4;

    public function __construct(private bool $withWeekday = true) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $days = [];

        foreach ((array) $value as $row) {
            $weekday = $this->withWeekday && is_array($row) ? ($row['weekday'] ?? null) : 1;

            if (! is_array($row) || ! in_array((int) $weekday, range(1, 7), true)) {
                $fail(__('Check the hours: each range must end after it starts.'));

                return;
            }

            if (! $this->isTime($row['start'] ?? null) || ! $this->isTime($row['end'] ?? null)) {
                $fail(__('Use times like 09:30, in steps of 5 minutes.'));

                return;
            }

            if ($row['end'] < $row['start'] || ($row['end'] === '00:00' && $row['start'] !== '00:00')) {
                $fail(__('A shift cannot run past midnight. End the day at 23:55 and start the next day at 00:00.'));

                return;
            }

            if ($row['end'] === $row['start']) {
                $fail(__('Check the hours: each range must end after it starts.'));

                return;
            }

            $days[(int) $weekday][] = [$row['start'], $row['end']];
        }

        foreach ($days as $ranges) {
            if (count($ranges) > self::MAX_PER_DAY) {
                $fail(__('A day can have at most :count time ranges.', ['count' => self::MAX_PER_DAY]));

                return;
            }

            sort($ranges);

            for ($i = 1; $i < count($ranges); $i++) {
                if ($ranges[$i][0] <= $ranges[$i - 1][1]) {
                    $fail(__('Two time ranges on one day overlap or touch. Join them into one.'));

                    return;
                }
            }
        }
    }

    private function isTime(mixed $value): bool
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $value, $match) === 1 && (int) $match[2] % 5 === 0;
    }
}
