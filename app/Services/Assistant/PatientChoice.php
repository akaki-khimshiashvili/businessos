<?php

namespace App\Services\Assistant;

use Carbon\CarbonImmutable;

/**
 * Whether a patient's own words choose one exact visit out of the times that were offered to them. The model says "they
 * agreed to 14:00 with this doctor", but a "yes", or a message with only a name and a number, picks nothing when several
 * times were offered: booking then would put the patient into a time they never chose.
 *
 * A time, a day, a doctor, or a word like "the second" or "the later one" all choose; what is checked is that the
 * patient's words tell the chosen visit apart from every other offered one.
 *
 * @phpstan-type Option array{date: string, time: string, doctor: int|null, name: string}
 */
class PatientChoice
{
    /** Words that point at one of several offers without naming it: "the second", "the last one", "the later". */
    private const SELECTORS = '/(?<!\p{L})(?:პირველ(?!ად)|მეორე|მესამე|მეოთხე|ბოლო|ადრეულ|უადრეს|გვიანდელ|უგვიანეს|pirvel(?!ad)|meore|mesame|bolo|first|second|third|fourth|last|earlier|earliest|later|latest|перв(?!ичн)|втор(?!ник)|трет|четв[её]рт|последн|ранн|поздн|раньше|позже)/iu';

    /** Georgian number words for an hour, and the hour each one is. */
    private const HOUR_WORDS = ['ერთ' => 1, 'ორ' => 2, 'სამ' => 3, 'ოთხ' => 4, 'ხუთ' => 5, 'ექვს' => 6, 'შვიდ' => 7, 'რვა' => 8, 'ცხრა' => 9, 'ათ' => 10, 'თერთმეტ' => 11, 'თორმეტ' => 12];

    /** The same in Latin letters, always followed by "ze" or "saatze". */
    private const HOUR_WORDS_LATIN = ['ert' => 1, 'or' => 2, 'sam' => 3, 'otx' => 4, 'otkh' => 4, 'xut' => 5, 'khut' => 5, 'eqvs' => 6, 'shvid' => 7, 'rva' => 8, 'cxra' => 9, 'tsxra' => 9, 'at' => 10, 'tertmet' => 11, 'tormet' => 12];

    private const ENGLISH_HOURS = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12];

    private const RUSSIAN_HOURS = ['час' => 1, 'два' => 2, 'три' => 3, 'четыре' => 4, 'пять' => 5, 'шесть' => 6, 'семь' => 7, 'восемь' => 8, 'девять' => 9, 'десять' => 10, 'одиннадцать' => 11, 'двенадцать' => 12];

    /** Weekdays (Monday = 1), as stems in Georgian, Latin letters, English and Russian. */
    private const WEEKDAYS = [
        1 => 'ორშაბათ|orshabat|monday|понедельник',
        2 => 'სამშაბათ|samshabat|tuesday|вторник',
        3 => 'ოთხშაბათ|otxshabat|otkhshabat|wednesday|сред',
        4 => 'ხუთშაბათ|xutshabat|khutshabat|hutshabat|thursday|четверг',
        5 => 'პარასკევ|paraskev|friday|пятниц',
        6 => '(?<!\p{L})შაბათ|(?<![a-z])shabat|saturday|суббот',
        7 => 'კვირა|kvira|sunday|воскресень',
    ];

    /** Georgian month stems with their number, for "21 დეკემბერს". */
    private const MONTHS = ['იანვ' => 1, 'თებერვ' => 2, 'მარტ' => 3, 'აპრილ' => 4, 'მაის' => 5, 'ივნის' => 6, 'ივლის' => 7, 'აგვისტ' => 8, 'სექტემბ' => 9, 'ოქტომბ' => 10, 'ნოემბ' => 11, 'დეკემბ' => 12];

    /**
     * @param  list<Option>|null  $options  The visits that were offered, when they are known; null when they are not.
     * @param  list<string>  $offeredTimes  The clock times the latest offer in the chat named.
     * @param  array{date: string, time: string, doctor: int|null, name: string}  $chosen
     * @param  string|null  $service  The service's name, so "first consultation" is not read as "the first one".
     */
    public function chose(string $patientText, array $chosen, string $today, ?array $options, array $offeredTimes, ?string $service = null): bool
    {
        $text = $this->plain($patientText);
        $selecting = $service !== null && $service !== '' ? str_ireplace(mb_strtolower($service), ' ', $text) : $text;

        if ($options === null) {
            $others = collect($offeredTimes)->unique()->reject(fn (string $time): bool => $time === $chosen['time'])
                ->map(fn (string $time): array => ['date' => $chosen['date'], 'time' => $time, 'doctor' => $chosen['doctor'], 'name' => $chosen['name']])->values()->all();

            // Nothing was offered: they have to have named the time themselves.
            if ($offeredTimes === []) {
                return $this->namesTime($text, $chosen['time']);
            }
        } else {
            $others = collect($options)->reject(fn (array $option): bool => $option['date'] === $chosen['date'] && $option['time'] === $chosen['time'] && $option['doctor'] === $chosen['doctor'])->values()->all();
        }

        // One offer only (or none other than the chosen one): agreeing to it is choosing it.
        if ($others === []) {
            return true;
        }

        if (preg_match(self::SELECTORS, $selecting) === 1) {
            // "The second one" can be checked against the order the times were written in.
            $ordinal = $this->ordinal($selecting);

            return $ordinal === null || count($offeredTimes) < 2 || ($offeredTimes[$ordinal === -1 ? array_key_last($offeredTimes) : $ordinal - 1] ?? null) === $chosen['time'];
        }

        $time = $this->namesTime($text, $chosen['time']);
        $day = $this->namesDay($text, $chosen['date'], $today);
        $doctor = $chosen['name'] !== '' && $this->namesDoctor($text, $chosen['name']);

        foreach ($others as $other) {
            $apart = ($time && $other['time'] !== $chosen['time'])
                || ($day && $other['date'] !== $chosen['date'])
                || ($doctor && $other['doctor'] !== $chosen['doctor']);

            if (! $apart) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the patient's own words name both this day and this time.
     */
    public function names(string $patientText, string $date, string $time, string $today): bool
    {
        $text = $this->plain($patientText);

        return $this->namesTime($text, $time) && $this->namesDay($text, $date, $today);
    }

    /**
     * The offered times a patient's words point at without a full date: "the 11:30 one", "the later one", "the second",
     * "the last one" (also in Georgian and Russian). One entry is a clear answer, several are still ambiguous, none means
     * the words point at nothing.
     *
     * @param  list<Option>  $options  The offered times, in the order they were told
     * @return list<Option>
     */
    public function pointed(string $patientText, array $options, ?string $service = null, string $today = ''): array
    {
        $options = array_values($options);

        if ($options === []) {
            return [];
        }

        $text = $this->plain($patientText);
        $text = $service !== null && $service !== '' ? str_ireplace(mb_strtolower($service), ' ', $text) : $text;

        $timed = array_values(array_filter($options, fn (array $option): bool => $this->namesTime($text, $option['time'])));

        if ($timed !== []) {
            $day = array_values(array_filter($timed, fn (array $option): bool => $today !== '' && $this->namesDay($text, $option['date'], $today)));

            return $day !== [] ? $day : $timed;
        }

        $last = count($options) - 1;

        if (preg_match('/(?<!\p{L})(?:ბოლო|bolo|last|последн)/u', $text) === 1) {
            return [$options[$last]];
        }

        if (preg_match('/(?<!\p{L})(?:გვიან|gvian|later|latest|позже|поздн)/u', $text) === 1) {
            return $last === 1 ? [$options[$last]] : array_slice($options, 1);
        }

        if (preg_match('/(?<!\p{L})(?:ადრე(?!ულ)|adre|earlier|раньше|ранн)/u', $text) === 1) {
            return $last === 1 ? [$options[0]] : array_slice($options, 0, $last);
        }

        $ordinal = $this->ordinal($text);

        return $ordinal === null || $ordinal === -1 || ! isset($options[$ordinal - 1]) ? [] : [$options[$ordinal - 1]];
    }

    /**
     * Their words in lower case, without what only looks like a time or a day: phone numbers.
     */
    private function plain(string $text): string
    {
        $text = preg_replace_callback('/\+?\d[\d \t\-()]{7,}\d/u', fn (array $match): string => strlen((string) preg_replace('/\D/', '', $match[0])) >= 9 ? ' ' : $match[0], $text) ?? $text;

        return mb_strtolower(SpokenTime::withHalfHours($text));
    }

    /**
     * The place a patient counted to ("the second one" is 2, "the last one" is -1), or null when they pointed in some other way.
     */
    private function ordinal(string $text): ?int
    {
        return match (true) {
            preg_match('/(?<!\p{L})(?:ბოლო|bolo|last|последн)/u', $text) === 1 => -1,
            preg_match('/(?<!\p{L})(?:პირველ(?!ად)|pirvel(?!ad)|first|перв(?!ичн))/u', $text) === 1 => 1,
            preg_match('/(?<!\p{L})(?:მეორე|meore|second|втор(?!ник))/u', $text) === 1 => 2,
            preg_match('/(?<!\p{L})(?:მესამე|mesame|third|трет)/u', $text) === 1 => 3,
            preg_match('/(?<!\p{L})(?:მეოთხე|fourth|четв[её]рт)/u', $text) === 1 => 4,
            default => null,
        };
    }

    private function namesTime(string $text, string $time): bool
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));

        preg_match_all('/(?<![\d:.])([01]?\d|2[0-3])[:.]([0-5]\d)(?![\d])/u', $text, $explicit, PREG_SET_ORDER);

        foreach ($explicit as $match) {
            if ($this->sameHour((int) $match[1], $hour) && (int) $match[2] === $minute) {
                return true;
            }
        }

        // "6", "6-ზე", "6pm": only the full hour, because "5" never means 17:30.
        if ($minute === 0) {
            preg_match_all('/(?<![\d:.])(\d{1,2})(?![\d:.]|\d)/u', $text, $digits);

            foreach ($digits[1] as $digit) {
                if ($this->sameHour((int) $digit, $hour)) {
                    return true;
                }
            }

            foreach ($this->hourWords($text) as $spoken) {
                if ($this->sameHour($spoken, $hour)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * An hour as the patient wrote it ("6") is the 24-hour one ("18") when it is the afternoon hour of it.
     */
    private function sameHour(int $written, int $hour): bool
    {
        return $written === $hour || ($hour >= 13 && $written === $hour - 12) || ($hour === 12 && $written === 0);
    }

    /**
     * @return list<int>
     */
    private function hourWords(string $text): array
    {
        $found = [];

        foreach (self::HOUR_WORDS as $word => $hour) {
            if (preg_match('/(?<!\p{L})'.$word.'(?:ზე|\s*საათ)/u', $text) === 1) {
                $found[] = $hour;
            }
        }

        foreach (self::HOUR_WORDS_LATIN as $word => $hour) {
            if (preg_match('/(?<![a-z])'.$word.'(?:ze|\s*saat)/u', $text) === 1) {
                $found[] = $hour;
            }
        }

        foreach (self::ENGLISH_HOURS as $word => $hour) {
            if (preg_match('/(?<![a-z])'.$word.'(?:\s*(?:o\'?clock|pm|am))/u', $text) === 1) {
                $found[] = $hour;
            }
        }

        foreach (self::RUSSIAN_HOURS as $word => $hour) {
            if (preg_match('/(?:в\s+'.$word.'(?!\p{L})|(?<!\p{L})'.$word.'\s+час)/u', $text) === 1) {
                $found[] = $hour;
            }
        }

        return $found;
    }

    private function namesDay(string $text, string $date, string $today): bool
    {
        $day = CarbonImmutable::parse($date, 'UTC');

        if (str_contains($text, $date)) {
            return true;
        }

        if ($today !== '') {
            $read = SpokenDay::read($text, $today);

            if (in_array($date, [...$read['dates'], ...$read['flexible']], true)) {
                return true;
            }
        }

        if (preg_match('/'.self::WEEKDAYS[$day->dayOfWeekIso].'/iu', $text) === 1) {
            return true;
        }

        $tomorrow = CarbonImmutable::parse($today, 'UTC')->addDay()->toDateString();

        if ($date === $tomorrow && preg_match('/(?<!\p{L})(?:ხვალ|xval|tomorrow|завтра)/u', $text) === 1) {
            return true;
        }

        $ahead = SpokenTime::daysAhead($text);

        if ($ahead !== null && $ahead >= 2 && $date === CarbonImmutable::parse($today, 'UTC')->addDays($ahead)->toDateString()) {
            return true;
        }

        foreach (self::MONTHS as $stem => $month) {
            if ($day->month === $month && preg_match('/(?<!\d)0?'.$day->day.'\s*'.$stem.'/u', $text) === 1) {
                return true;
            }
        }

        return preg_match('/(?<!\d)0?'.$day->day.'[.\/]0?'.$day->month.'(?!\d)/', $text) === 1;
    }

    private function namesDoctor(string $text, string $name): bool
    {
        foreach (preg_split('/\s+/u', mb_strtolower($name)) ?: [] as $word) {
            if (mb_strlen($word) >= 3 && str_contains($text, mb_substr($word, 0, max(3, mb_strlen($word) - 2)))) {
                return true;
            }
        }

        return false;
    }
}
