<?php

namespace App\Services\Assistant;

use Carbon\CarbonImmutable;

/**
 * Which day people mean, read by code from their own words, so that a booking never depends on how the quick model reads
 * "zeg", "otxshabats" or "25-shi".
 *
 * Georgian is compared by sound: Georgian and Latin letters, and the usual ways of typing one letter (kh/x/h, gh/g/R,
 * q/k, ts/c), come out the same. Every day found becomes a numbered mark in the text, so that what is said about it ("not
 * tomorrow", "after Friday") can be read from the words around the mark.
 *
 * @phpstan-type Reading array{dates: list<string>, from: string|null, to: string|null, not: list<string>, flexible: list<string>}
 */
final class SpokenDay
{
    private const GEORGIAN = [
        'ა' => 'a', 'ბ' => 'b', 'გ' => 'g', 'დ' => 'd', 'ე' => 'e', 'ვ' => 'v', 'ზ' => 'z', 'თ' => 't', 'ი' => 'i', 'კ' => 'k', 'ლ' => 'l', 'მ' => 'm', 'ნ' => 'n', 'ო' => 'o', 'პ' => 'p', 'ჟ' => 'j', 'რ' => 'r',
        'ს' => 's', 'ტ' => 't', 'უ' => 'u', 'ფ' => 'p', 'ქ' => 'k', 'ღ' => 'g', 'ყ' => 'k', 'შ' => 'S', 'ჩ' => 'C', 'ც' => 'c', 'ძ' => 'z', 'წ' => 'c', 'ჭ' => 'C', 'ხ' => 'x', 'ჯ' => 'j', 'ჰ' => 'h',
    ];

    /** Latin spellings of one Georgian sound; "sh" first, so that "xutshabats" is not read as "ts". */
    private const LATIN = ['tsh' => 'tS', 'sh' => 'S', 'ch' => 'C', 'kh' => 'x', 'gh' => 'g', 'dz' => 'z', 'ts' => 'c', 'tz' => 'c', 'ph' => 'p', 'q' => 'k', 'f' => 'p', 'w' => 'v'];

    /** Weekdays by sound, Monday = 1. Saturday comes last: the others end with it. */
    private const WEEKDAYS = [
        1 => 'or\s?[Ss]a?ba?[tc]',
        2 => 'sam\s?[Ss]a?ba?[tc]',
        3 => 'o(?:t?[xh]?\s?[Ss]|t?c)a?ba?[tc]',
        4 => '(?:[xhk]?ut[xh]?\s?[Ss]|[xh]uc)a?ba?[tc]',
        5 => 'p[ae]?r[ae]?[sS]k[ei]v',
        6 => '[Ss]a?ba?[tc]',
    ];

    private const ENGLISH_WEEKDAYS = [
        1 => 'mondays?', 2 => 'tues?days?|tusday|tues?', 3 => 'wed(?:ne|en|n)?sdays?|wensday|wed', 4 => 'th(?:u|ru|r)r?s?days?|thu(?:rs?)?', 5 => 'fridays?|firday|fri', 6 => 'sat[ue]rdays?|sat(?=\s*(?:at\s|\d|[?!.,]|$))', 7 => 'sundays?',
    ];

    private const RUSSIAN_WEEKDAYS = [
        1 => 'понедельник\p{L}*|пн', 2 => 'вторник\p{L}*|вт', 3 => 'сред[ауые]|ср', 4 => 'четверг\p{L}*|чт', 5 => 'пятниц\p{L}*|пт', 6 => 'суббот\p{L}*|сб', 7 => 'воскресень\p{L}*|вс',
    ];

    private const MONTHS = [
        1 => 'ianv', 2 => 'tebe?rv', 3 => 'mart(?=s|is|S|i|\s|$)', 4 => 'april', 5 => 'mais(?!\p{L}{3})', 6 => 'ivnis', 7 => 'ivlis', 8 => 'agvist', 9 => 'se[kp]tembe?r', 10 => 'oktombe?r', 11 => 'noembe?r', 12 => 'dekembe?r',
    ];

    private const ENGLISH_MONTHS = [
        1 => 'jan(?:uary)?', 2 => 'feb(?:ruary)?', 3 => 'mar(?:ch)?', 4 => 'apr(?:il)?', 5 => 'may', 6 => 'june?', 7 => 'july?', 8 => 'aug(?:ust)?', 9 => 'sept?(?:ember)?', 10 => 'oct(?:ober)?', 11 => 'nov(?:ember)?', 12 => 'dec(?:ember)?',
    ];

    private const RUSSIAN_MONTHS = [
        1 => 'январ', 2 => 'феврал', 3 => 'март', 4 => 'апрел', 5 => 'ма[яй]', 6 => 'июн', 7 => 'июл', 8 => 'август', 9 => 'сентябр', 10 => 'октябр', 11 => 'ноябр', 12 => 'декабр',
    ];

    /** Georgian numbers by sound, for "ოცდახუთ დეკემბერს" and "სამ დღეში". */
    private const NUMBERS = [
        'pirvel' => 1, 'ert' => 1, 'tertmet' => 11, 'tormet' => 12, 'camet' => 13, 'totxmet' => 14, 'txutmet' => 15, 'tekvsmet' => 16, 'Cvidmet' => 17, 'tvramet' => 18, 'cxramet' => 19,
        'or' => 2, 'sam' => 3, 'otx' => 4, 'xut' => 5, 'ekvs' => 6, 'Svid' => 7, 'rva' => 8, 'rv' => 8, 'cxra' => 9, 'cxr' => 9, 'at' => 10, 'oc' => 20,
    ];

    private const ENGLISH_NUMBERS = ['a' => 1, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7];

    private const RUSSIAN_NUMBERS = ['один' => 1, 'два' => 2, 'две' => 2, 'три' => 3, 'четыре' => 4, 'пять' => 5, 'шесть' => 6, 'семь' => 7];

    /** Endings a Georgian day can have; what they mean is in place(). */
    private const ENDING = '(?<end>isatvis|istvis|satvis|tvis|indel\p{L}*|amde|mde|idan|dan|sac|isac|ac|sve|ve|ze|is|as|s|i)?(?!\p{L})(?<after>(?<=is)\s+(?:Semdeg|mere)\p{L}*|\s+(?:Semdeg|mere)\p{L}*(?!\s+kvir))?(?<instead>(?<=is)\s+nacvlad\p{L}*)?(?<own>(?<=is|eli|elis|els)\s+(?:viz|javS|Cacer)\p{L}*)?';

    /** @var list<array{type: string, date: string, to: string|null, flexible: string|null}> */
    private array $marks = [];

    private CarbonImmutable $today;

    private function __construct(private string $text, string $today)
    {
        $this->today = CarbonImmutable::parse($today, 'UTC');
    }

    /**
     * The days the words name. "dates" are named one by one, "from" and "to" bound a stretch ("next week", "after
     * Friday"), "not" are days that do not suit, and "flexible" are later dates a weekday may mean as well.
     *
     * @return Reading
     */
    public static function read(string $text, string $today): array
    {
        return (new self($text, $today))->reading();
    }

    /**
     * The one day the words name, or null when they name none, several, or a stretch.
     */
    public static function one(string $text, string $today): ?string
    {
        $read = self::read($text, $today);

        return count($read['dates']) === 1 ? $read['dates'][0] : null;
    }

    /**
     * Whether the words say anything about the day.
     */
    public static function mentioned(string $text, string $today): bool
    {
        $read = self::read($text, $today);

        return $read['dates'] !== [] || $read['from'] !== null || $read['to'] !== null || $read['not'] !== [];
    }

    /**
     * Whether the words ask for some other day without naming one ("სხვა დღეს არ გაქვთ?"). Asking for a sooner one is not that.
     */
    public static function asksForAnother(string $text): bool
    {
        $text = mb_strtolower($text);
        $sounds = strtr(strtr($text, self::GEORGIAN), self::LATIN);

        return preg_match('/(?<!\p{L})sxva\s+d[gr]e|(?<!\p{L})(?:another|other|different)\s+(?:day|date)|друг\p{L}*\s+(?:день|дни|дату)/u', $sounds.' '.$text) === 1
            && preg_match('/adre|earlier|sooner|раньше/u', $sounds.' '.$text) !== 1;
    }

    /**
     * The day to look at: what the words say, with the model's own reading only where the words leave a choice.
     *
     * @param  list<string>  $offered  Days whose times were offered in this chat before
     * @return array{0: string|null, 1: bool} The day, and whether another day would do as well ("tomorrow or Friday", "next week")
     */
    public static function settle(string $text, ?string $model, string $today, array $offered = []): array
    {
        $read = self::read($text, $today);
        $dates = $read['dates'];

        if (count($dates) === 1) {
            // "Friday" after times were offered for the Friday of next week is that one.
            $later = $model !== null && in_array($model, $read['flexible'], true) && (in_array($model, $offered, true) || $dates[0] === $today);

            return [$later ? $model : $dates[0], false];
        }

        if ($dates !== []) {
            return [in_array($model, $dates, true) ? $model : min($dates), true];
        }

        if ($read['from'] !== null || $read['to'] !== null) {
            $from = $read['from'] ?? $today;
            $fits = $model !== null && $model >= $from && ($read['to'] === null || $model <= $read['to']);

            return [$fits ? $model : $from, true];
        }

        if ($read['not'] !== [] && ($model === null || in_array($model, $read['not'], true))) {
            return [CarbonImmutable::parse(max($read['not']), 'UTC')->addDay()->toDateString(), true];
        }

        return [$model, false];
    }

    /**
     * @return Reading
     */
    private function reading(): array
    {
        $text = mb_strtolower(preg_replace('/(?!\d{4}-\d{2}-\d{2}(?!\d))(?<!\d)\+?\d[\d \t\-()]{7,}\d/u', ' ', $this->text) ?? $this->text);
        $text = str_replace(['’', '‘', '`'], "'", $text);

        $text = $this->foreign($this->digits($text));
        $text = strtr(strtr($text, self::GEORGIAN), self::LATIN);
        $text = $this->georgian($text);

        return $this->conclude($text);
    }

    /**
     * 25.12, 25/12/2026, 2026-12-25.
     */
    private function digits(string $text): string
    {
        $text = $this->mark($text, '(?<!\d)(\d{4})-(\d{2})-(\d{2})(?!\d)', fn (array $m): ?CarbonImmutable => $this->date((int) $m[3], (int) $m[2], (int) $m[1]));

        return $this->mark($text, '(?<![\d.:\/])(\d{1,2})[.\/](\d{1,2})(?:[.\/](\d{4}|\d{2}))?(?![\d:]|[.\/]\d|\s*-?\s*(?:ზე|ze(?!\p{L})|საათ|saat|am\b|pm\b|ლარ|lar|gel|₾|%))', function (array $m): ?CarbonImmutable {
            $year = ($m[3] ?? '') === '' ? null : (int) $m[3] + (strlen($m[3]) === 2 ? 2000 : 0);
            [$day, $month] = (int) $m[2] > 12 ? [(int) $m[2], (int) $m[1]] : [(int) $m[1], (int) $m[2]];
            $date = $this->date($day, $month, $year);

            // "11.10" with no year may be a time of day: it is a date only when that date is near.
            return $date !== null && ($year !== null || $this->today->diffInDays($date) <= 90) ? $date : null;
        });
    }

    /**
     * English and Russian.
     */
    private function foreign(string $text): string
    {
        $words = fn (array $list): string => '(?:'.implode('|', array_map(fn (int $key, string $one): string => "(?<w{$key}>{$one})", array_keys($list), $list)).')';
        $which = fn (array $m): int => (int) substr((string) array_key_first(array_filter($m, fn (string $value, int|string $key): bool => is_string($key) && $value !== '' && preg_match('/^w\d+$/', $key) === 1, ARRAY_FILTER_USE_BOTH)), 1);
        $before = '(?:(?<rel>after|before|until|till|by|from|после|до|с|со)\s+(?:the\s+)?)?';
        $in = fn (array $numbers): string => '\d{1,2}|'.implode('|', array_keys($numbers));

        foreach ([[self::ENGLISH_MONTHS, '(?:st|nd|rd|th)?(?:\s+of)?', '(?!\p{L})'], [self::RUSSIAN_MONTHS, '(?:-?го|-?е)?', '\p{L}*']] as [$months, $ordinal, $end]) {
            $text = $this->mark($text, $before.'(?<![\d:.])(?<d>\d{1,2})'.$ordinal.'\s*'.$words($months).$end, fn (array $m): ?CarbonImmutable => $this->date((int) $m['d'], $which($m)));
            $text = $this->mark($text, $before.'(?<!\p{L})'.$words($months).$end.'\s+(?<d>\d{1,2})(?:st|nd|rd|th)?(?![\d:])', fn (array $m): ?CarbonImmutable => $this->date((int) $m['d'], $which($m)));
        }

        $text = $this->mark($text, $before.'(?<![\d:.])(\d{1,2})(?:st|nd|rd|th)(?!\p{L}|\s+(?:one|time|option|floor))', fn (array $m): ?CarbonImmutable => $this->dayOfMonth((int) $m[2]));
        $text = $this->mark($text, $before.'(?<![\d:.])(\d{1,2})(?:-?го(?:\s+числ\p{L}*)?|\s*числ\p{L}*)(?!\p{L})', fn (array $m): ?CarbonImmutable => $this->dayOfMonth((int) $m[2]));

        $text = $this->mark($text, '(?<!\p{L})in\s+('.$in(self::ENGLISH_NUMBERS).')\s+(day|week)s?(?!\p{L})', fn (array $m): CarbonImmutable => $this->today->addDays($this->number($m[1], self::ENGLISH_NUMBERS) * ($m[2] === 'week' ? 7 : 1)));
        $text = $this->mark($text, '(?<!\p{L})(?:a\s+)?week\s+(?:from\s+(?:today|now)|later)', fn (): CarbonImmutable => $this->today->addDays(7));
        $text = $this->mark($text, '(?<!\p{L})через\s+(?:('.$in(self::RUSSIAN_NUMBERS).')\s+)?(дн|ден|недел)\p{L}*', fn (array $m): CarbonImmutable => $this->today->addDays(($m[1] === '' ? 1 : $this->number($m[1], self::RUSSIAN_NUMBERS)) * ($m[2] === 'недел' ? 7 : 1)));

        // "Tomorrow's visit" is the one they have, not the day they want.
        $own = '(?<own>(?:\'s)?\s+(?:visit|appointment|booking|визит|при[её]м)(?!\s+(?:on|at|в|на))\p{L}*)?';

        // A weekday, alone or of a certain week.
        $text = $this->mark($text, '(?<!\p{L})'.$words(self::ENGLISH_WEEKDAYS).'\s+(?:(?<next>next)|this)\s+week(?!\p{L})', fn (array $m): CarbonImmutable => $this->ofWeek($which($m), ($m['next'] ?? '') !== '' ? 1 : 0));
        $text = $this->mark($text, '(?<!\p{L})'.$words(self::RUSSIAN_WEEKDAYS).'\s+(?:на\s+)?(?:(?<next>следующ\p{L}*)|эт\p{L}*)\s+недел\p{L}*', fn (array $m): CarbonImmutable => $this->ofWeek($which($m), ($m['next'] ?? '') !== '' ? 1 : 0));

        $text = $this->stretch($text, '(?<!\p{L})(?:next\s+week|(?:на\s+)?следующ\p{L}*\s+недел\p{L}*)(?!\p{L})', $this->week(1));
        $text = $this->stretch($text, '(?<!\p{L})(?:(?:later\s+)?this\s+week(?!\s*end)|(?:на\s+)?этой\s+недел\p{L}*)(?!\p{L})', $this->week(0));
        $text = $this->stretch($text, '(?<!\p{L})(?:(?:the\s+|this\s+)?weekends?|(?:на\s+)?выходн\p{L}*)(?!\p{L})', $this->weekend());

        foreach (['(?:(?<next>next)\s+|this\s+)?' => self::ENGLISH_WEEKDAYS, '(?:(?<next>следующ\p{L}*)\s+|эт\p{L}*\s+)?' => self::RUSSIAN_WEEKDAYS] as $next => $days) {
            $text = $this->mark($text, '(?<!\p{L})'.$before.'(?<!\p{L})'.$next.$words($days).'(?!\p{L})'.$own, fn (array $m): array => $this->weekday($which($m), ($m['next'] ?? '') !== ''));
        }

        foreach ([2 => '(?:the\s+)?day\s+after\s+tom+or+ow|послезавтра', 1 => 'tom+or+ow|tmr+w?|2mor+ow?|завтра\p{L}*', 0 => 'today|tonight|сегодня\p{L}*'] as $ahead => $pattern) {
            $text = $this->mark($text, '(?<!\p{L})'.$before.'(?<!\p{L})(?:'.$pattern.')(?!\p{L})'.$own, fn (): CarbonImmutable => $this->today->addDays($ahead));
        }

        return $text;
    }

    /**
     * Georgian, already written by sound.
     */
    private function georgian(string $text): string
    {
        // "Another day", "which day", "any day" say "დღეს" and do not mean today.
        $text = preg_replace('/(?<!\p{L})(?:sxva|romel\p{L}*|ra|im|imave|ert|meore|nebismier|kovel|kvela)\s+d[gr]e(?:s|ze)?(?!\p{L})/u', ' ', $text) ?? $text;

        $numbers = implode('|', array_keys(self::NUMBERS));
        $number = "(?<n>\d{1,2}|oc(?:da(?:{$numbers}))?i?|(?:{$numbers})i?)";
        $months = '(?:'.implode('|', array_map(fn (int $month, string $one): string => "(?<w{$month}>{$one})", array_keys(self::MONTHS), self::MONTHS)).')';
        $month = fn (array $m): int => (int) collect(self::MONTHS)->keys()->first(fn (int $one): bool => ($m["w{$one}"] ?? '') !== '');

        // 25-28 დეკემბერს, 25 ან 26 დეკემბერს: the month belongs to both.
        $text = preg_replace_callback("/(?<![\d:.⟦])(\d{1,2})\s?(-|–|an|da)\s?(?=\d{1,2}\s*-?\s*{$months})/u", function (array $m) use ($month): string {
            $date = $this->date((int) $m[1], $month($m));

            return $date === null ? $m[0] : $this->put('at', $date).' ';
        }, $text) ?? $text;

        $text = $this->mark($text, "(?<![\d:.⟦\p{L}]){$number}\s*-?\s*(?:Si|s)?\s*{$months}\p{L}{0,3}?".self::ENDING, fn (array $m): ?CarbonImmutable => $this->date($this->spoken($m['n']), $month($m)));
        $text = $this->mark($text, "(?<!\p{L}){$months}\p{L}*\s+(?<n>\d{1,2})(?![\d:])\s*-?\s*(?:Si|s)?(?!\p{L})", fn (array $m): ?CarbonImmutable => $this->date((int) $m['n'], $month($m)));
        $text = $this->mark($text, "(?<![\d:.⟦\p{L}]){$number}\s*-?\s*(?:s\s+)?r[iu]?[cs]xv(?:\p{L}{0,2}?)".self::ENDING, fn (array $m): ?CarbonImmutable => $this->dayOfMonth($this->spoken($m['n'])));
        $text = $this->mark($text, '(?<![\d:.⟦\p{L}])(?<n>\d{1,2}|ocda\p{L}+?|oc)\s?-?\s?Si(?!\p{L})', fn (array $m): ?CarbonImmutable => $this->dayOfMonth($this->spoken($m['n'])));

        // სამ დღეში, ერთი კვირის შემდეგ.
        $text = $this->mark($text, "(?<![\d⟦\p{L}]){$number}\s*(?<unit>d[gr]|kvir)(?:eSi|aSi|is\s+(?:Semdeg|mere)\p{L}*)(?!\p{L})", fn (array $m): ?CarbonImmutable => ($count = $this->spoken($m['n'])) < 1 ? null : $this->today->addDays($count * ($m['unit'] === 'kvir' ? 7 : 1)));

        // შემდეგი კვირის პარასკევს, ამ კვირის შაბათს.
        $week = '(?<!\p{L})(?:(?<next>(?:Semdeg|momdevno|momaval)\p{L}*)|am|mimdinare)\s+kviri?';

        foreach (self::WEEKDAYS + [7 => 'kvira'] as $day => $sound) {
            $text = $this->mark($text, $week.'(?:s|as|aSi)\s+(?:(?:an|da)\s+)?'.$sound.self::ENDING, fn (array $m): CarbonImmutable => $this->ofWeek($day, ($m['next'] ?? '') !== '' ? 1 : 0));
        }

        $text = $this->stretch($text, '(?<!\p{L})kviris\s+bolo\p{L}*', [$this->ofWeek(5, 0), $this->ofWeek(7, 0)]);
        $text = $this->stretch($text, '(?<!\p{L})(?:Semdeg|momdevno|momaval)\p{L}*\s+kvir(?:a|as|aSi|is|isTvis|istvis|aze)(?!\p{L})', $this->week(1));
        $text = $this->stretch($text, '(?<!\p{L})(?:am|mimdinare)\s+kvir(?:a|as|aSi|is|istvis)(?!\p{L})', $this->week(0));
        $text = $this->stretch($text, '(?<!\p{L})[Ss]a?ba?[tc]\p{L}{0,2}\s?[-–]?\s?kvira(?:s|ze|obit)?(?!\p{L})', $this->weekend());

        foreach (self::WEEKDAYS as $day => $sound) {
            $text = $this->mark($text, '(?<!\p{L})(?:(?<next>(?:Semdeg|momdevno|momaval)\p{L}*)\s+)?'.$sound.'(?:is?(?=dan|mde)|a(?=mde))?'.self::ENDING, fn (array $m): array => $this->weekday($day, ($m['next'] ?? '') !== ''));
        }

        // "კვირას" is Sunday; "ერთი კვირა", "კვირაში ორჯერ" are weeks.
        $text = $this->mark($text, '(?<!\p{L})(?<!ert |erti |ori |sami |or |sam )kvira(?=s|ze|mde|dan|d[gr]|\s+d[gr]e|\s*[?!.,]|\s+(?:dil|sagam)|$)(?:\s?d[gr]e)?'.self::ENDING, fn (): array => $this->weekday(7, false));

        foreach ([3 => 'mazeg', 2 => 'zeg', 1 => '(?:[xh]va+l|xvla|xvl|kval)', 0 => 'd[gr]e(?=s|is|vandel)(?:vandel\p{L}*)?'] as $ahead => $sound) {
            $text = $this->mark($text, '(?<!\p{L})'.$sound.self::ENDING, fn (): CarbonImmutable => $this->today->addDays($ahead));
        }

        return $text;
    }

    /**
     * Reads what is said about every marked day, clause by clause.
     *
     * @return Reading
     */
    private function conclude(string $text): array
    {
        $refused = [];
        $clauses = preg_split('/(?<=[,.;!?\n])|(?<!\p{L})(?=(?:magram|ogond|but|а|но)(?!\p{L}))/u', $text) ?: [];

        foreach ($clauses as $clause) {
            $refused = [...$refused, ...$this->refusedIn($clause)];
        }

        $kept = array_diff_key($this->marks, array_flip($refused));
        $not = array_values(array_unique(array_column(array_filter(array_intersect_key($this->marks, array_flip($refused)), fn (array $mark): bool => $mark['type'] === 'at'), 'date')));

        // "Move tomorrow's visit to Friday", "from Friday to Saturday": the first day is where the visit is now.
        $kept = array_filter($kept, fn (array $mark): bool => $mark['type'] !== 'own');
        $days = array_filter($kept, fn (array $mark): bool => $mark['type'] === 'at');
        $dates = array_values(array_diff(array_unique(array_column($days, 'date')), $not));
        sort($dates);
        $from = null;
        $to = null;

        foreach ($dates === [] ? $kept : [] as $mark) {
            match ($mark['type']) {
                'before' => $to = CarbonImmutable::parse($mark['date'], 'UTC')->subDay()->toDateString(),
                'after' => $from = CarbonImmutable::parse($mark['date'], 'UTC')->addDay()->toDateString(),
                'source' => $from = $mark['date'],
                'stretch' => [$from, $to] = [$mark['date'], $mark['to']],
                default => null,
            };
        }

        return ['dates' => $dates, 'from' => $from, 'to' => $to !== null && $to < ($from ?? $this->today->toDateString()) ? null : $to, 'not' => $not, 'flexible' => array_values(array_filter(array_column($days, 'flexible')))];
    }

    /**
     * The marks of the days this clause says no to.
     *
     * @return list<int>
     */
    private function refusedIn(string $clause): array
    {
        $question = str_contains($clause, '?');
        $clause = preg_replace('/(?<!\p{L})(?:[xh]om\s+ar|tu\s+ara?|an\s+ara|or\s+not|нет\s+ли|или\s+нет)(?!\p{L})/u', ' ', $clause) ?? $clause;

        // "Tomorrow no, Friday": a bare "ara" is about the day right before it.
        preg_match_all('/⟦(\d+)⟧\s*(?:ara|no|нет)(?!\p{L})/u', $clause, $plain);
        preg_match_all('/(?<!\p{L})(?:not|не)\s+(?:on\s+|в\s+|на\s+)?⟦(\d+)⟧/u', $clause, $direct);
        $refused = array_map('intval', [...$plain[1], ...$direct[1]]);

        if ($question && $plain[1] !== []) {
            $refused = array_map('intval', $direct[1]);
        }

        // The first person says it does not suit; anything else in a question ("ხვალ არ გაქვთ?") only asks politely.
        $mine = '(?:ar|ver|vegar|agar)\s+(?:m(?!uSa)|v|Sem|gam|damj)\p{L}*|dakavebul\p{L}*\s+var|garda|(?:i\s+)?(?:can\'?t|cannot|[wv]on\'?t)(?!\s+(?:you|i\s+(?:come|book)))|(?:doesn\'?t|does\s+not|don\'?t)\s+(?:[wv]ork|suit|[wv]ant)|(?:i\'?m\s+)?busy|except|не\s+(?:могу|смогу|получ|подход|хочу|устра)\p{L}*|занят\p{L}*|кроме';
        $others = '(?:ar|ver|vegar|agar)\s+(?!gak|gek|gik|ari|ikn|Seizl|muSa|ikneb)\p{L}+';
        $pattern = '/⟦(?<mark>\d+)⟧|(?<!\p{L})(?<no>'.$mine.($question ? '' : '|'.$others).')(?!\p{L})/u';
        preg_match_all($pattern, $clause, $tokens, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $open = [];
        $waiting = false;

        foreach ($tokens as $token) {
            if ($token['mark'] !== null) {
                if ($waiting) {
                    $refused[] = (int) $token['mark'];
                    $waiting = false;
                } else {
                    $open[] = (int) $token['mark'];
                }

                continue;
            }

            $waiting = $open === [] || preg_match('/^(?:except|кроме)$/u', (string) $token['no']) === 1;
            $refused = [...$refused, ...($waiting ? [] : $open)];
            $open = $waiting ? $open : [];
        }

        return array_values(array_unique($refused));
    }

    /**
     * Replaces every match with a mark for its day.
     *
     * @param  callable(array<int|string, string>): (CarbonImmutable|array{0: CarbonImmutable, 1: CarbonImmutable|null}|null)  $day
     */
    private function mark(string $text, string $pattern, callable $day): string
    {
        return preg_replace_callback('/'.$pattern.'/u', function (array $match) use ($day): string {
            $found = $day($match);
            [$date, $flexible] = is_array($found) ? $found : [$found, null];

            return $date === null ? $match[0] : ' '.$this->put($this->place($match), $date, flexible: $flexible).' ';
        }, $text) ?? $text;
    }

    /**
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $days
     */
    private function stretch(string $text, string $pattern, array $days): string
    {
        return preg_replace_callback('/'.$pattern.'/u', fn (): string => ' '.$this->put('stretch', $days[0], $days[1]).' ', $text) ?? $text;
    }

    private function put(string $type, CarbonImmutable $date, ?CarbonImmutable $to = null, ?CarbonImmutable $flexible = null): string
    {
        $this->marks[] = ['type' => $type, 'date' => $date->toDateString(), 'to' => $to?->toDateString(), 'flexible' => $flexible?->toDateString()];

        return '⟦'.array_key_last($this->marks).'⟧';
    }

    /**
     * What the word before the day or the ending on it makes of it: the day itself, before it, after it, from it.
     *
     * @param  array<int|string, string>  $match
     */
    private function place(array $match): string
    {
        $end = $match['end'] ?? '';

        return match (true) {
            ($match['after'] ?? '') !== '', in_array($match['rel'] ?? '', ['after', 'после'], true) => 'after',
            in_array($end, ['mde', 'amde'], true), in_array($match['rel'] ?? '', ['before', 'until', 'till', 'by', 'до'], true) => 'before',
            in_array($end, ['dan', 'idan'], true), ($match['instead'] ?? '') !== '', in_array($match['rel'] ?? '', ['from', 'с', 'со'], true) => 'source',
            ($match['own'] ?? '') !== '' => 'own',
            default => 'at',
        };
    }

    /**
     * The next such weekday (today counts), and the one a week later. "Next Friday" said in a week whose Friday is still
     * to come may mean either: the nearest is taken, the later one stays possible.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function weekday(int $day, bool $next): array
    {
        $date = $this->today->addDays(($day - $this->today->dayOfWeekIso + 7) % 7);

        if ($next && $date->equalTo($this->today)) {
            $date = $date->addDays(7);
        }

        return [$date, $date->addDays(7)];
    }

    private function ofWeek(int $day, int $weeksAhead): CarbonImmutable
    {
        return $this->today->startOfWeek()->addDays($weeksAhead * 7 + $day - 1);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function week(int $weeksAhead): array
    {
        return [$weeksAhead === 0 ? $this->today : $this->ofWeek(1, $weeksAhead), $this->ofWeek(7, $weeksAhead)];
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function weekend(): array
    {
        return [$this->today->dayOfWeekIso === 7 ? $this->today : $this->ofWeek(6, 0), $this->ofWeek(7, 0)];
    }

    /**
     * The next time this date comes round, or the exact one when the year is given. Null when there is no such date.
     */
    private function date(int $day, int $month, ?int $year = null): ?CarbonImmutable
    {
        foreach ($year !== null ? [$year] : [$this->today->year, $this->today->year + 1] as $candidate) {
            if ($month >= 1 && $month <= 12 && checkdate($month, $day, $candidate)) {
                $date = CarbonImmutable::create($candidate, $month, $day, 0, 0, 0, 'UTC');

                if ($year !== null || $date->greaterThanOrEqualTo($this->today)) {
                    return $date;
                }
            }
        }

        return null;
    }

    private function dayOfMonth(int $day): ?CarbonImmutable
    {
        foreach ([0, 1, 2] as $months) {
            $month = $this->today->startOfMonth()->addMonths($months);

            if ($day >= 1 && $day <= $month->daysInMonth && $month->addDays($day - 1)->greaterThanOrEqualTo($this->today)) {
                return $month->addDays($day - 1);
            }
        }

        return null;
    }

    /**
     * A Georgian number by sound ("ocdaxut", "sam", "25").
     */
    private function spoken(string $number): int
    {
        $number = is_numeric($number) ? $number : preg_replace('/i$/', '', $number);

        return match (true) {
            is_numeric($number) => (int) $number,
            isset(self::NUMBERS[$number]) => self::NUMBERS[$number],
            str_starts_with((string) $number, 'ocda') => 20 + (self::NUMBERS[substr((string) $number, 4)] ?? -20),
            default => 0,
        };
    }

    /**
     * @param  array<string, int>  $words
     */
    private function number(string $number, array $words): int
    {
        return $words[$number] ?? (int) $number;
    }
}
