<?php

namespace App\Support;

/**
 * A service length for people to read, the same everywhere (website, booking page, mail): "45 min", "1 h", "1 h 30 min".
 * The same rule lives in resources/js/lib/duration.ts: change both together.
 */
final class Duration
{
    public static function format(int $minutes): string
    {
        if ($minutes < 60) {
            return __(':count min', ['count' => $minutes]);
        }

        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return $rest === 0
            ? __(':hours h', ['hours' => $hours])
            : __(':hours h :minutes min', ['hours' => $hours, 'minutes' => $rest]);
    }
}
