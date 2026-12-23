<?php

namespace App\Services\Assistant;

/**
 * Days and hours the way people say them, which the quick model gets wrong: "ზეგ" is the day after tomorrow (not
 * tomorrow), and "ხუთის ნახევარი" is half past FOUR ("half of the fifth hour"), not half past five.
 */
final class SpokenTime
{
    /** Days from today, by the words for them. */
    private const RELATIVE_DAYS = [
        3 => '(?<!\p{L})(?:მაზეგ|mazeg)(?!\p{L})',
        2 => '(?<!\p{L})(?:ზეგ(?:ისთვის)?|zeg(?:istvis)?|(?:the\s+)?day\s+after\s+tomorrow|послезавтра)(?!\p{L})',
        1 => '(?<!\p{L})(?:ხვალ(?:ისთვის)?|(?:x|kh)val(?:istvis)?|tomorrow|tmrw|завтра)(?!\p{L})',
        0 => '(?<!\p{L})(?:დღეს|dges|dghes|today|сегодня)(?!\p{L})',
    ];

    /** "I can't", "not": the day or hour next to it may be the one they do NOT want. */
    private const NEGATION = '/(?<!\p{L})(?:არა?|ვერ|ვეღარ|აღარ|ar|ara|ver|veghar|vegar|aghar|agar|not|can\'?t|cannot|won\'?t|не|нет)(?!\p{L})/u';

    /** "ხომ არ გაქვთ …?" is a polite question, not a no. */
    private const POLITE = '/(?<!\p{L})(?:ხომ\s+არ|(?:x|kh)om\s+ar|нет\s+ли)(?!\p{L})/u';

    /** The hour a Georgian half belongs to, in the genitive ("ხუთის ნახევარი"), Georgian and Latin letters. */
    private const HALF_OF = [
        'პირველის' => 1, 'ორის' => 2, 'სამის' => 3, 'ოთხის' => 4, 'ხუთის' => 5, 'ექვსის' => 6, 'შვიდის' => 7, 'რვის' => 8, 'ცხრის' => 9, 'ათის' => 10, 'თერთმეტის' => 11, 'თორმეტის' => 12,
        'pirvelis' => 1, 'oris' => 2, 'samis' => 3, 'otxis' => 4, 'otkhis' => 4, 'othis' => 4, 'xutis' => 5, 'khutis' => 5, 'hutis' => 5, 'eqvsis' => 6, 'ekvsis' => 6, 'shvidis' => 7, 'rvis' => 8, 'cxris' => 9, 'tsxris' => 9, 'tskhris' => 9, 'atis' => 10, 'tertmetis' => 11, 'tormetis' => 12,
    ];

    /**
     * How many days from today the words name (0-3), or null when they name none, several different ones, or say that a day does not suit.
     */
    public static function daysAhead(string $text): ?int
    {
        // "სხვა დღეს" (another day) and "რომელ დღეს" (which day) say "დღეს" and do not mean today.
        $text = preg_replace('/(?<!\p{L})(?:სხვა|რომელ|რომელიმე|რა|იმ|იმავე|ერთ|მეორე|sxva|skhva|romel|romelime|ra|im|imave|ert|meore)\s+(?:დღეს|dges|dghes)(?!\p{L})/u', ' ', mb_strtolower($text)) ?? $text;
        $found = [];

        foreach (self::RELATIVE_DAYS as $days => $pattern) {
            $text = preg_replace('/'.$pattern.'/u', ' ', $text, -1, $count) ?? $text;

            if ($count > 0) {
                $found[] = $days;
            }
        }

        return count($found) === 1 && ! self::refuses($text) ? $found[0] : null;
    }

    /**
     * Every day from today (0-3) the words name, whatever they say about it.
     *
     * @return list<int>
     */
    public static function daysNamed(string $text): array
    {
        $text = mb_strtolower($text);
        $found = [];

        foreach (self::RELATIVE_DAYS as $days => $pattern) {
            $text = preg_replace('/'.$pattern.'/u', ' ', $text, -1, $count) ?? $text;

            if ($count > 0) {
                $found[] = $days;
            }
        }

        return $found;
    }

    /**
     * Whether the words also name a day of their own (a weekday, a date, a day of the month): then "tomorrow" is not the only word on it.
     */
    public static function namesCalendarDay(string $text): bool
    {
        return preg_match('/შაბათ|პარასკევ|კვირა|shabat|parask|kvira|(?:mon|tues|wednes|thurs|fri|satur|sun)day|понедельник|вторник|сред[ауы]|четверг|пятниц|суббот|воскресень'
            .'|(?<!\d)\d{1,2}[.\/]\d{1,2}(?!\d)|\d\s*(?:რიცხვ|ricxv|rickhv|числ)|იანვ|თებერვ|მარტ(?:ს|ის)|აპრილ|მაის(?:ს|ის)(?!\p{L})|ივნის|ივლის|აგვისტ|სექტემბ|ოქტომბ|ნოემბ|დეკემბ/u', mb_strtolower($text)) === 1;
    }

    /**
     * The words with every Georgian half hour written as digits: "ხუთის ნახევარზე" becomes "4:30".
     */
    public static function withHalfHours(string $text): string
    {
        return preg_replace_callback(self::halfPattern(), fn (array $match): string => self::halfHour($match).':30 ', $text) ?? $text;
    }

    /**
     * The half hours said in the words, as said and as written ("4:30").
     *
     * @return array<string, string>
     */
    public static function halfHours(string $text): array
    {
        preg_match_all(self::halfPattern(), $text, $matches, PREG_SET_ORDER);

        return collect($matches)->mapWithKeys(fn (array $match): array => [trim($match[0]) => self::halfHour($match).':30'])->all();
    }

    /**
     * The start the client means when they said one half hour and no other clock time: morning or afternoon as the model
     * read it, otherwise the usual one (1:30 to 8:30 is the afternoon). Null when the words say no such time.
     */
    public static function halfHourStart(string $text, ?string $read): ?string
    {
        $halves = array_unique(array_values(self::halfHours($text)));

        if (count($halves) !== 1 || preg_match('/(?<!\d)\d{1,2}[:.]\d{2}(?!\d)/', $text) === 1 || self::refuses($text)) {
            return null;
        }

        $hour = (int) $halves[0];
        $morning = preg_match('/დილ|(?<!\p{L})dil/u', mb_strtolower($text)) === 1;
        $late = $hour === 12 ? 12 : $hour + 12;

        if ($morning || $hour === 12) {
            return sprintf('%02d:30', $hour);
        }

        if ($read !== null) {
            $minutes = (int) substr($read, 0, 2) * 60 + (int) substr($read, 3);

            return sprintf('%02d:30', abs($hour * 60 + 30 - $minutes) <= abs($late * 60 + 30 - $minutes) ? $hour : $late);
        }

        return sprintf('%02d:30', $hour <= 8 ? $late : $hour);
    }

    /**
     * The one clock time written in digits ("13:00", "3-ზე"), or null when there is none, there are several, or it is a limit
     * ("after 13:00") or not wanted.
     */
    public static function clockTime(string $text): ?string
    {
        $text = mb_strtolower($text);

        $exact = preg_match_all('/(?<![\d:.])([01]?\d|2[0-3]):([0-5]\d)(?![\d:])/', $text, $times, PREG_SET_ORDER);
        $bare = preg_match_all('/(?<![\d:.,\-])(1[0-2]|[1-9])\s?(?:-?(?:ზე|ze)|საათზე|saatze|saatis?tvis)(?!\p{L})/u', $text, $hours, PREG_SET_ORDER);

        // "5-ზე მეტი", "პეკინის 5-ზე ხართ?": a number of people or of a house.
        if ($bare > 0 && preg_match('/მეტ|ნაკლებ|ხართ|მდებარე|მისამართ|ქუჩ|met[iz]|nakleb|xart|khart|misamart|qucha/u', $text) === 1) {
            return null;
        }

        if ($exact + $bare !== 1 || self::refuses($text)
            || preg_match('/შემდეგ|(?<!\p{L})(?:მდე|დან|mde|dan)(?!\p{L})|მერე|ადრე|shemdeg|mere|\bafter\b|\bbefore\b|\buntil\b|\bfrom\b|\bby\b|(?<!\p{L})(?:после|до|с)(?!\p{L})/u', $text) === 1) {
            return null;
        }

        // "3-ზე" is three in the afternoon: nobody books a visit at three in the morning.
        return $exact === 1
            ? sprintf('%02d:%s', (int) $times[0][1], $times[0][2])
            : sprintf('%02d:00', (int) $hours[0][1] + ((int) $hours[0][1] <= 7 ? 12 : 0));
    }

    /**
     * Whether the words add something to what was said before ("გელ-ლაქიც", "კიდევ", "also"). "მაინც" (anyway), "რაღაც"
     * (something) and "თუნდაც" (even if) end the same way and add nothing.
     */
    public static function saysAsWell(string $text): bool
    {
        return preg_match('/(?<!\p{L})(?!(?:რა|ვინ|სადა|რომელი|როგორ|მაინ|თუნდა|არ|ვერ|\p{L}*ღა)ც(?!\p{L}))\p{L}*\p{L}{2}ც(?!\p{L})|(?<!\p{L})(?:კიდევ|ასევე|kidev|aseve|also|too|another|one more|ещё|еще|тоже)(?!\p{L})/u', mb_strtolower($text)) === 1;
    }

    /**
     * Whether the words ask for one more visit besides the one they have ("შაბათს 12:00-ზეც მინდა", "I also want…"), and
     * not only whether it would be possible.
     */
    public static function asksForOneMore(string $text): bool
    {
        $text = mb_strtolower($text);

        return ! str_contains($text, '?') && ! self::refuses($text)
            && self::saysAsWell($text)
            && preg_match('/მინდა|გვინდა|ჩამწერ|ჩაგვწერ|დამიჯავშნ|minda|gvinda|chamwer|chamicer|damijavshn|\bwant\b|\bbook\b|\bneed\b|хочу|запиш/u', $text) === 1;
    }

    /**
     * The clock times up to 11:59 in the words, as the afternoon hours they may mean: "7:30-ზე" is often 19:30.
     *
     * @return list<string>
     */
    public static function asAfternoon(string $text): array
    {
        preg_match_all('/(?<![\d:.])(0?[1-9]|1[01])(?::([0-5]\d)(?!\d)|(?=\s?(?:-?(?:ზე|ის|ze|is)|საათ|saat)))/u', mb_strtolower($text), $times, PREG_SET_ORDER);

        return array_map(fn (array $time): string => sprintf('%02d:%s', (int) $time[1] + 12, $time[2] ?? '00'), $times);
    }

    /**
     * Whether the words say no to something ("არ მინდა", "not then"); a polite "ხომ არ" is no refusal.
     */
    public static function refuses(string $text): bool
    {
        return preg_match(self::NEGATION, preg_replace(self::POLITE, ' ', mb_strtolower($text)) ?? $text) === 1;
    }

    private static function halfPattern(): string
    {
        return '/(?<![\p{L}\d:.])(?:('.implode('|', array_keys(self::HALF_OF)).')|(1[0-2]|[1-9])\s*-?\s*(?:ის|is))\s+(?:ნახევარ|na(?:x|kh|h)evar)\p{L}*/iu';
    }

    /**
     * @param  array<int, string>  $match
     */
    private static function halfHour(array $match): int
    {
        $of = ($match[1] ?? '') !== '' ? self::HALF_OF[mb_strtolower($match[1])] : (int) $match[2];

        return $of === 1 ? 12 : $of - 1;
    }
}
