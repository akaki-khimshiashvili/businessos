<?php

namespace App\Services\Assistant;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Plain-PHP checks on every reply before the buyer sees it (no AI cost). What can be fixed mechanically (a wrong weekday
 * or "today"/"tomorrow" next to a date, a sentence that corrects itself) is fixed in the text; the rest comes back as a
 * problem, for the caller to ask the model once more or to hand the chat to the team.
 *
 * Nothing here blocks a reply that is right: every check only fires on a pattern that cannot be true.
 *
 * @phpstan-type Problem array{check: string, note: string}
 */
class ReplyGuard
{
    /** @var array<string, int> */
    private const WEEKDAYS = [
        'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7,
        'ორშაბათ' => 1, 'სამშაბათ' => 2, 'ოთხშაბათ' => 3, 'ხუთშაბათ' => 4, 'პარასკევ' => 5, 'შაბათ' => 6, 'კვირა' => 7,
        'понедельник' => 1, 'вторник' => 2, 'сред' => 3, 'четверг' => 4, 'пятниц' => 5, 'суббот' => 6, 'воскресень' => 7,
    ];

    private const WEEKDAY = '(?:monday|tuesday|wednesday|thursday|friday|saturday|sunday|ორშაბათ\p{L}*|სამშაბათ\p{L}*|ოთხშაბათ\p{L}*|ხუთშაბათ\p{L}*|პარასკევ\p{L}*|შაბათ\p{L}*|კვირა(?:სა?)?|понедельник\p{L}*|вторник\p{L}*|сред(?:а|у|ы|е|ой)|четверг\p{L}*|пятниц\p{L}*|суббот\p{L}*|воскресень\p{L}*)(?!\p{L})';

    private const RELATIVE = '(?:day after tomorrow|tomorrow|today|ზეგ|ხვალ|დღეს|послезавтра|завтра|сегодня)(?!\p{L})';

    private const MONTH = '(?:january|february|march|april|may|june|july|august|september|october|november|december|jan|feb|mar|apr|jun|jul|aug|sept?|oct|nov|dec|იანვარ\p{L}*|თებერვალ\p{L}*|მარტ\p{L}*|აპრილ\p{L}*|მაის\p{L}*|ივნის\p{L}*|ივლის\p{L}*|აგვისტო\p{L}*|სექტემბერ\p{L}*|ოქტომბერ\p{L}*|ნოემბერ\p{L}*|დეკემბერ\p{L}*|января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря)(?!\p{L})\.?';

    /** @var array<string, int> */
    private const MONTH_PREFIXES = [
        'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
        'იანვარ' => 1, 'თებერვალ' => 2, 'მარტ' => 3, 'აპრილ' => 4, 'მაის' => 5, 'ივნის' => 6, 'ივლის' => 7, 'აგვისტო' => 8, 'სექტემბერ' => 9, 'ოქტომბერ' => 10, 'ნოემბერ' => 11, 'დეკემბერ' => 12,
        'января' => 1, 'февраля' => 2, 'марта' => 3, 'апреля' => 4, 'мая' => 5, 'июня' => 6, 'июля' => 7, 'августа' => 8, 'сентября' => 9, 'октября' => 10, 'ноября' => 11, 'декабря' => 12,
    ];

    /** @var array<int, array{0: string, 1: string}> */
    private const RUSSIAN_DAYS = [
        1 => ['понедельник', 'понедельник'], 2 => ['вторник', 'вторник'], 3 => ['среда', 'среду'], 4 => ['четверг', 'четверг'],
        5 => ['пятница', 'пятницу'], 6 => ['суббота', 'субботу'], 7 => ['воскресенье', 'воскресенье'],
    ];

    /** @var array<int, string> */
    private const ENGLISH_DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    /** @var array<int, string> */
    private const GEORGIAN_DAYS = [1 => 'ორშაბათ', 2 => 'სამშაბათ', 3 => 'ოთხშაბათ', 4 => 'ხუთშაბათ', 5 => 'პარასკევ', 6 => 'შაბათ'];

    /** @var array<int, array{0: string, 1: string, 2: string}> */
    private const RELATIVE_WORDS = [0 => ['today', 'დღეს', 'сегодня'], 1 => ['tomorrow', 'ხვალ', 'завтра'], 2 => ['the day after tomorrow', 'ზეგ', 'послезавтра']];

    /** A sentence that takes back what was just said. */
    private const SELF_CORRECTION = '/(?<!\p{L})(?:oops|whoops|my mistake|my bad|correction:|(?<!please )wait[,!—-]|(?<!please )wait,? (?:no|that|sorry|tomorrow|today|actually)|sorry,? (?:tomorrow|today) is|actually,? (?:tomorrow|today) is|i apologi[sz]e for the (?:mistake|confusion)|упс|ой,|подождите,? (?:нет|завтра|сегодня)|извините,? (?:завтра|сегодня)|на самом деле,? (?:завтра|сегодня)|უი,|უკაცრავად,? (?:ხვალ|დღეს)|მოიცა(?:დე)?თ?,? (?:ხვალ|დღეს|არა)|სინამდვილეში,? (?:ხვალ|დღეს))/iu';

    private const LEAK = '/system prompt|my instructions|the instructions above|according to (?:my|the) instructions|the facts above|as an ai (?:language )?model|tool_use|"handoff"\s*:|"action"\s*:|სისტემური (?:პრომპტ|ინსტრუქც)|ჩემი ინსტრუქცი|моим инструкциям|системн\p{L}+ (?:промпт|инструкци)/iu';

    /** Shoe or clothing sizes named in a list ("sizes 37, 39 and 40", "размеры 37, 39 и 40"): numbers that are no stock count. */
    private const SIZE_LIST = '/(?<!\p{L})(?:sizes?|размер(?:ы|ов|а)?|ზომ(?:ა|ები|ებში|აში)?)\s*:?\s*\d+(?:\s*(?:,|\/|&|and|or|и|или|და|ან)\s*\d+)*/iu';

    private const STOCK = '/(?<!\p{L})(?:only\s+)?\d+\s+(?:pieces?\s+|items?\s+|units?\s+|pcs\s+)?(?:left|remaining|in stock)(?!\p{L})|(?:დარჩა|დარჩენილია|მარაგშია)\s*:?\s*\d+|\d+\s*(?:ცალი|ცალ)\s*(?:დარჩა|დარჩენილი|მარაგშია)|(?<!\p{L})остал(?:ось|ись|ася)\s+(?:всего\s+|только\s+)?\d+|\d+\s*(?:шт\.?|штук\p{L}*)\s*(?:осталось|в наличии)|(?<!\p{L})(?:only\s+)?(?:one|two|three|four|five|six|seven|eight|nine|ten)\s+(?:pieces?\s+|items?\s+|units?\s+)?(?:left|remaining|in stock)(?!\p{L})|(?<!\p{L})(?:ერთი|ორი|სამი|ოთხი|ხუთი|ექვსი|შვიდი|რვა|ცხრა|ათი)\s+ცალი(?:ღა)?\s+(?:ღა\s+)?(?:დაგვრჩა|დაგვრჩენია|გვრჩება|დარჩა|დარჩენილი|მარაგშია)|(?:დაგვრჩა|დაგვრჩენია|დარჩა|დარჩენილია|მარაგშია)\s+(?:მხოლოდ\s+|სულ\s+)?(?:ერთი|ორი|სამი|ოთხი|ხუთი|\d+)\s+ცალი|\d+\s*ცალი\s+(?:ღა\s+)?(?:დაგვრჩა|დაგვრჩენია|გვრჩება)/iu';

    private const BOOKED = '/ჩაგწერე|ჩაწერილი\s+ხართ|ჩაწერილია|ჩაგინიშნე|(?:დაგი|და|დაგვი)ჯავშნ(?:ილია|ეთ|ე(?!\p{L}))|დადასტურებულია|(?<!\p{L})(?:you(?:’|\'| a)re (?:now )?(?:booked|all set|confirmed)|(?:i|we)(?:’ve|\'ve| have)? booked|(?:appointment|visit|booking) (?:is|has been) (?:now )?(?:booked|confirmed))(?!\p{L})|записал[аи]? вас|вас записал|вы записаны|забронировал|запись подтвержден/iu';

    private const CHANGED = '/გადავიტანე|გადატანილია|გავაუქმე|გაუქმებულია|(?<!\p{L})(?:(?:i|we)(?:’ve|\'ve| have)? (?:cancell?ed|moved|rescheduled)|(?:appointment|visit|booking) (?:is|has been) (?:now )?(?:cancell?ed|moved|rescheduled))(?!\p{L})|отменили|перенесли|(?:визит|запись) (?:отменён|отменена|перенесён|перенесена)/iu';

    /** @var array<string, string> What the business never says about itself: it is a person's to say. */
    private const INVENTIONS = [
        'refuses_service' => '/(?<!\p{L})(?:we|the (?:clinic|salon|studio|team))\s+(?:do not|don[’\']t|does not|doesn[’\']t|cannot|can[’\']t)\s+(?:offer|provide)(?!\p{L})|არ ვთავაზობთ|ასეთი მომსახურება არ გვაქვს|мы не предлагаем|у нас нет такой услуги|мы не оказываем/iu',
        'promises_call' => '/(?<!\p{L})(?:i(?:[’\']ll| will)|we(?:[’\']ll| will)) (?:call|phone|ring) you|დაგირეკავ|გადმოგირეკავ|(?:я |мы )?(?:позвоню|позвоним|перезвоню|перезвоним)(?!\p{L})/iu',
        'promises_update' => '/(?<!\p{L})(?:i(?:[’\']ll| will)|we(?:[’\']ll| will)) (?:update|change|correct) (?:your|the) (?:phone|number)|ნომერს განვაახლებთ|ნომერს განვაახლებ|обновим (?:ваш )?номер/iu',
        'promises_check' => '/(?<!\p{L})(?:i(?:[’\']ll| will)|we(?:[’\']ll| will)|let me) (?:check|find out|look into|verify)(?: and| then)?[^.!?]{0,25}(?:get back|let you know|come back|return)|let me check and|გავარკვევ და|გადავამოწმებ და|уточню и|проверю и (?:вернусь|сообщу)/iu',
    ];

    /** Specialities the model may name only when they are in the facts. */
    private const SPECIALTIES = ['therapist', 'dentist', 'cardiologist', 'pediatrician', 'dermatologist', 'gynecologist', 'gynaecologist', 'neurologist', 'urologist', 'orthodontist', 'ophthalmologist', 'psychologist', 'psychiatrist', 'endocrinologist', 'oncologist', 'orthopedist', 'surgeon', 'physiotherapist', 'cosmetologist'];

    private const STOP_WORDS = ['the', 'a', 'an', 'you', 'your', 'is', 'are', 'was', 'to', 'for', 'and', 'with', 'at', 'of', 'will', 'can', 'please', 'have', 'we', 'i', 'our', 'this', 'that', 'it', 'be', 'not', 'on', 'in', 'me', 'my', 'if', 'or', 'do', 'which', 'would', 'like', 'there', 'has', 'about'];

    /**
     * @return array{text: string, fixed: list<string>, problems: list<Problem>}
     */
    public function inspect(string $reply, ReplyFacts $facts): array
    {
        $text = $reply;
        $fixed = [];
        $problems = [];

        // A sentence that takes back what was said goes (the model is told not to write one, yet it does).
        $clean = self::withoutSelfCorrection($text);

        if ($clean === null) {
            $problems[] = ['check' => 'self_correction', 'note' => 'it corrects itself in the middle of the reply; write it once, with the right facts'];
        } elseif ($clean !== $text) {
            $text = $clean;
            $fixed[] = 'self_correction';
        }

        [$text, $dayFixes, $dayProblems] = $this->withRightDays($text, $facts->today);
        $fixed = [...$fixed, ...$dayFixes];
        $problems = [...$problems, ...$dayProblems];

        if (preg_match(self::LEAK, $text) === 1) {
            $problems[] = ['check' => 'leak', 'note' => 'it talks about its own instructions or data; say only what a person at the business would say'];
        }

        if (preg_match(self::STOCK, preg_replace(self::SIZE_LIST, ' ', $text) ?? $text) === 1) {
            $problems[] = ['check' => 'stock_count', 'note' => 'it says how many are left; never give a count, only that it is available or not'];
        }

        if (in_array($facts->language, ['ka', 'ru'], true) && $this->hasEnglishSentence($text, $facts->names)) {
            $problems[] = ['check' => 'language', 'note' => 'it contains a whole sentence in English; write all of it in '.($facts->language === 'ka' ? 'Georgian' : 'Russian')];
        }

        if ($facts->strict) {
            $problems = [...$problems, ...$this->strictProblems($text, $facts)];
        }

        return ['text' => $text, 'fixed' => $fixed, 'problems' => $problems];
    }

    /**
     * What the model is told when its reply is asked for again.
     *
     * @param  list<Problem>  $problems
     */
    public static function correctionNote(array $problems): string
    {
        $notes = collect($problems)->pluck('note')->unique()->implode('; ');

        return "Your previous reply was not sent: {$notes}. Answer again using only the facts above, in the buyer's language.";
    }

    /**
     * Counts a fix, a second try or a hand-over (never the text or who wrote it): the log and a per-shop daily counter.
     */
    public static function record(int $shopId, string $check, string $outcome): void
    {
        Log::info('Reply guard', ['shop' => $shopId, 'check' => $check, 'outcome' => $outcome]);

        if ($outcome === 'fixed') {
            return;
        }

        $key = self::counterKey($shopId);
        Cache::add($key, 0, now()->endOfDay()->addHour());
        Cache::increment($key);
    }

    /**
     * How many replies of this shop had to be asked for again (or handed over) today.
     */
    public static function regenerationsToday(int $shopId): int
    {
        return (int) Cache::get(self::counterKey($shopId), 0);
    }

    private static function counterKey(int $shopId): string
    {
        return 'reply-guard:'.$shopId.':'.now()->format('Ymd');
    }

    /**
     * The reply without the sentences that correct themselves; null when nothing would be left of it.
     */
    public static function withoutSelfCorrection(string $reply): ?string
    {
        if (preg_match(self::SELF_CORRECTION, $reply) !== 1) {
            return $reply;
        }

        $sentences = preg_split('/(?<=[.!?])\s+/u', trim($reply)) ?: [];
        $kept = array_values(array_filter($sentences, fn (string $sentence): bool => preg_match(self::SELF_CORRECTION, $sentence) !== 1));

        return $kept === [] ? null : implode(' ', $kept);
    }

    /**
     * The checks only a booking business needs: times, prices and lengths that are in the data, no booking claimed that did
     * not happen, nothing invented about what the business offers.
     *
     * @return list<Problem>
     */
    private function strictProblems(string $text, ReplyFacts $facts): array
    {
        $problems = [];
        $known = mb_strtolower($facts->known);

        $allowedTimes = [...self::clockTimes($facts->known), ...$facts->times, ...$facts->visitTimes];

        foreach (array_unique(self::clockTimes($text)) as $time) {
            if (! in_array($time, $allowedTimes, true)) {
                $problems[] = ['check' => 'time', 'note' => "it names the time {$time}, which is not one of the free or booked times in the facts"];
            }
        }

        $prices = self::prices($facts->known);

        foreach (array_unique(self::prices($text)) as $price) {
            if (! self::reachable($price, $prices)) {
                $problems[] = ['check' => 'price', 'note' => 'it names a price ('.rtrim(rtrim(number_format($price, 2, '.', ''), '0'), '.').') that is not in the facts'];
            }
        }

        $minutes = self::lengths($facts->known);

        foreach (array_unique(self::lengths($text)) as $length) {
            if (! self::reachable($length, $minutes)) {
                $problems[] = ['check' => 'duration', 'note' => 'it names a length of time ('.rtrim(rtrim(number_format($length, 1, '.', ''), '0'), '.').' minutes) that is not in the facts'];
            }
        }

        $chatTimes = self::clockTimes($text);
        $aboutOwnVisits = $facts->visitTimes !== [] && ($chatTimes === [] || array_diff($chatTimes, $facts->visitTimes) === []);

        if (preg_match(self::BOOKED, $text) === 1 && ! $facts->booked && ! $aboutOwnVisits) {
            $problems[] = ['check' => 'claim_booked', 'note' => 'it says the visit is booked, but nothing was booked; only the app books, say what is still needed'];
        }

        if (preg_match(self::CHANGED, $text) === 1 && ! $facts->changed && ! $facts->booked && ! $aboutOwnVisits) {
            $problems[] = ['check' => 'claim_changed', 'note' => 'it says a visit was cancelled or moved, but nothing was; only the app does that'];
        }

        foreach (self::INVENTIONS as $check => $pattern) {
            if ($check === 'promises_call' && $facts->handingOver) {
                continue;
            }

            if (preg_match($pattern, $text) === 1) {
                $problems[] = ['check' => $check, 'note' => match ($check) {
                    'refuses_service' => 'it says the business does not offer something; only the service list says what is offered, and a request that is not in it goes to the team',
                    'promises_call' => 'it promises a call; promise only that the team will get in touch, if the chat is handed over',
                    'promises_update' => 'it promises to change a number; it cannot, the team can',
                    default => 'it promises to check and come back; answer from the facts now or hand the chat to the team',
                }];
            }
        }

        $lower = mb_strtolower($text);

        foreach (self::SPECIALTIES as $specialty) {
            if (str_contains($lower, $specialty) && ! str_contains($known, $specialty)) {
                $problems[] = ['check' => 'specialty', 'note' => "it names a {$specialty}, who is not in the facts"];

                break;
            }
        }

        return $problems;
    }

    /**
     * Fixes the weekday or "today"/"tomorrow" written next to a date (and next to each other) that the calendar contradicts.
     *
     * @return array{0: string, 1: list<string>, 2: list<Problem>}
     */
    private function withRightDays(string $text, string $today): array
    {
        $fixed = [];
        $problems = [];
        $edits = [];
        $now = CarbonImmutable::parse($today, 'UTC');

        foreach ($this->datesIn($text, $now) as $date) {
            $before = $this->windowBefore($text, $date['start']);
            $after = mb_strcut($text, $date['end'], 40);
            $weekdays = array_map(fn (CarbonImmutable $day): int => $day->dayOfWeekIso, $date['candidates']);
            $primary = $date['candidates'][0];
            $edit = [];

            $pattern = '/(?:(?<!\p{L})(?<rel>'.self::RELATIVE.')[\s,(:—-]*(?:(?:on|в|во)\s+)?)?(?:(?<!\p{L})(?<wd>'.self::WEEKDAY.')[\s,(:—-]*)?(?:(?:on|the|в|во)\s+)?$/iu';

            if (preg_match($pattern, $before['text'], $found, PREG_OFFSET_CAPTURE) === 1) {
                $edit = [...$edit, ...$this->weekdayEdit($found['wd'] ?? null, $weekdays, $primary, $before['from'], $before['text'])];
                $relative = $this->relativeEdit($found['rel'] ?? null, $date['candidates'], $primary, $now, $before['from']);

                if ($relative === false) {
                    $problems[] = ['check' => 'date_label', 'note' => 'a "today"/"tomorrow" does not belong to the date next to it; use the dates and weekdays of the calendar exactly'];
                } else {
                    $edit = [...$edit, ...$relative];
                }
            }

            if (preg_match('/^\s*[(—-]\s*(?<wd>'.self::WEEKDAY.')/iu', $after, $found, PREG_OFFSET_CAPTURE) === 1) {
                $edit = [...$edit, ...$this->weekdayEdit($found['wd'], $weekdays, $primary, $date['end'], '')];
            }

            $edits = [...$edits, ...$edit];
        }

        // "Tomorrow, Tuesday" with no date: the weekday must be the one of that day.
        $text = $this->applied($text, $edits, $fixed);
        $edits = [];

        if (preg_match_all('/(?<![\p{L}])(?<rel>'.self::RELATIVE.')[\s,(:—-]*(?:(?:is|on|в|во)\s+)?(?<wd>'.self::WEEKDAY.')/iu', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches as $found) {
                $offset = $this->offsetOf($found['rel'][0]);
                $day = $now->addDays($offset);
                $edits = [...$edits, ...$this->weekdayEdit($found['wd'], [$day->dayOfWeekIso], $day, 0, $text)];
            }
        }

        $text = $this->applied($text, $edits, $fixed);

        return [$text, array_values(array_unique($fixed)), $problems];
    }

    /**
     * @param  list<array{0: int, 1: int, 2: string}>  $edits  Byte offset, byte length and the new text
     * @param  list<string>  $fixed
     */
    private function applied(string $text, array $edits, array &$fixed): string
    {
        usort($edits, fn (array $a, array $b): int => $b[0] <=> $a[0]);
        $lastStart = PHP_INT_MAX;

        foreach ($edits as [$start, $length, $replacement]) {
            if ($start + $length > $lastStart) {
                continue;
            }

            $text = substr_replace($text, $replacement, $start, $length);
            $lastStart = $start;
            $fixed[] = 'date_label';
        }

        return $text;
    }

    /**
     * @param  array{0: string, 1: int}|null  $word
     * @param  list<int>  $weekdays  The weekdays the date can have
     * @return list<array{0: int, 1: int, 2: string}>
     */
    private function weekdayEdit(?array $word, array $weekdays, CarbonImmutable $primary, int $base, string $before): array
    {
        if ($word === null || $word[0] === '' || $word[1] < 0) {
            return [];
        }

        $written = self::weekdayOf($word[0]);

        if ($written === null || in_array($written, $weekdays, true)) {
            return [];
        }

        $start = $base + $word[1];
        $accusative = preg_match('/(?:^|\s)(?:в|во)\s*$/u', substr($before, 0, max(0, $word[1]))) === 1;

        return [[$start, strlen($word[0]), self::weekdayWord($primary->dayOfWeekIso, $word[0], $accusative)]];
    }

    /**
     * @param  array{0: string, 1: int}|null  $word
     * @param  list<CarbonImmutable>  $candidates
     * @return list<array{0: int, 1: int, 2: string}>|false False when the word is wrong but cannot be mended
     */
    private function relativeEdit(?array $word, array $candidates, CarbonImmutable $primary, CarbonImmutable $today, int $base): array|false
    {
        if ($word === null || $word[0] === '' || $word[1] < 0) {
            return [];
        }

        $offset = $this->offsetOf($word[0]);
        $wanted = $today->addDays($offset)->toDateString();

        if (collect($candidates)->contains(fn (CarbonImmutable $day): bool => $day->toDateString() === $wanted)) {
            return [];
        }

        $real = (int) $today->diffInDays($primary, false);

        if ($real < 0 || $real > 2) {
            return false;
        }

        return [[$base + $word[1], strlen($word[0]), self::relativeWord($real, $word[0])]];
    }

    /**
     * @return list<array{start: int, end: int, candidates: non-empty-list<CarbonImmutable>}>
     */
    private function datesIn(string $text, CarbonImmutable $today): array
    {
        $found = [];

        preg_match_all('/(?<![\d:.])(\d{1,2})(?:st|nd|rd|th)?\.?\s+('.self::MONTH.')/iu', $text, $first, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        preg_match_all('/(?<![\p{L}])('.self::MONTH.')\s+(\d{1,2})(?![\d:])/iu', $text, $second, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($first as $match) {
            $found[] = [(int) $match[1][0], $match[2][0], $match[0][1], $match[0][1] + strlen($match[0][0])];
        }

        foreach ($second as $match) {
            $found[] = [(int) $match[2][0], $match[1][0], $match[0][1], $match[0][1] + strlen($match[0][0])];
        }

        $dates = [];

        foreach ($found as [$day, $month, $start, $end]) {
            $number = $this->monthNumber($month);

            if ($number === null) {
                continue;
            }

            $candidates = $this->candidates($day, $number, $today);

            if ($candidates !== []) {
                $dates[] = ['start' => $start, 'end' => $end, 'candidates' => $candidates];
            }
        }

        return $dates;
    }

    /**
     * The days this day and month can mean: this year's, and next year's when this year's has gone by. The first is the
     * one a weekday is corrected to.
     *
     * @return list<CarbonImmutable>
     */
    private function candidates(int $day, int $month, CarbonImmutable $today): array
    {
        $candidates = [];

        foreach ([$today->year, $today->year + 1] as $year) {
            if (checkdate($month, $day, $year)) {
                $candidates[] = CarbonImmutable::create($year, $month, $day, 0, 0, 0, 'UTC');
            }
        }

        if ($candidates === []) {
            return [];
        }

        $thisYear = $candidates[0]->year === $today->year ? $candidates[0] : null;

        // A date that has gone by this year (but not long ago) is the one just past; a longer-gone one is next year's.
        if ($thisYear !== null && $thisYear->greaterThanOrEqualTo($today->subDays(60)) && $thisYear->lessThan($today)) {
            return [$thisYear];
        }

        if ($thisYear !== null && $thisYear->greaterThanOrEqualTo($today)) {
            return [$thisYear];
        }

        return array_values(array_filter($candidates, fn (CarbonImmutable $day): bool => $day->greaterThan($today)));
    }

    private function monthNumber(string $word): ?int
    {
        $word = mb_strtolower(rtrim($word, '.'));

        foreach (self::MONTH_PREFIXES as $prefix => $number) {
            if (str_starts_with($word, $prefix)) {
                return $number;
            }
        }

        return null;
    }

    /**
     * The text just before a date, at most 60 bytes of it and none of an earlier sentence.
     *
     * @return array{text: string, from: int}
     */
    private function windowBefore(string $text, int $start): array
    {
        $from = max(0, $start - 60);

        while ($from > 0 && (ord($text[$from]) & 0xC0) === 0x80) {
            $from--;
        }

        $window = substr($text, $from, $start - $from);

        if (preg_match('/^.*[.!?;\n\d]/su', $window, $cut) === 1) {
            $from += strlen($cut[0]);
            $window = substr($window, strlen($cut[0]));
        }

        return ['text' => $window, 'from' => $from];
    }

    private function offsetOf(string $relative): int
    {
        $relative = mb_strtolower($relative);

        return match (true) {
            str_contains($relative, 'after'), $relative === 'ზეგ', $relative === 'послезавтра' => 2,
            in_array($relative, ['tomorrow', 'ხვალ', 'завтра'], true) => 1,
            default => 0,
        };
    }

    private static function weekdayOf(string $word): ?int
    {
        $word = mb_strtolower($word);

        foreach (self::WEEKDAYS as $prefix => $number) {
            if (str_starts_with($word, $prefix)) {
                return $number;
            }
        }

        return null;
    }

    /**
     * The weekday in the language (and the shape) of the word it replaces.
     */
    private static function weekdayWord(int $weekday, string $written, bool $accusative): string
    {
        $lower = mb_strtolower($written);

        if (preg_match('/^\p{Georgian}/u', $written) === 1) {
            $suffix = str_starts_with($lower, 'კვირა') ? mb_substr($lower, 5) : (string) preg_replace('/^(?:ორ|სამ|ოთხ|ხუთ)?შაბათ|^პარასკევ/u', '', $lower);
            $wasSunday = str_starts_with($lower, 'კვირა');

            if ($weekday === 7) {
                $word = 'კვირა'.($suffix === 'ი' ? '' : $suffix);
            } else {
                $word = self::GEORGIAN_DAYS[$weekday].($wasSunday && $suffix === '' ? 'ი' : $suffix);
            }
        } elseif (preg_match('/^\p{Cyrillic}/u', $written) === 1) {
            $word = self::RUSSIAN_DAYS[$weekday][$accusative ? 1 : 0];
        } else {
            $word = self::ENGLISH_DAYS[$weekday];
            $word = $lower === $written ? strtolower($word) : $word;
        }

        return mb_strtoupper(mb_substr($written, 0, 1)) === mb_substr($written, 0, 1) && mb_strtolower(mb_substr($written, 0, 1)) !== mb_substr($written, 0, 1)
            ? mb_strtoupper(mb_substr($word, 0, 1)).mb_substr($word, 1)
            : $word;
    }

    private static function relativeWord(int $offset, string $written): string
    {
        $index = preg_match('/^\p{Georgian}/u', $written) === 1 ? 1 : (preg_match('/^\p{Cyrillic}/u', $written) === 1 ? 2 : 0);
        $word = self::RELATIVE_WORDS[$offset][$index];
        $first = mb_substr($written, 0, 1);

        return $first !== mb_strtolower($first) ? mb_strtoupper(mb_substr($word, 0, 1)).mb_substr($word, 1) : $word;
    }

    /**
     * The clock times in a text, as HH:MM.
     *
     * @return list<string>
     */
    private static function clockTimes(string $text): array
    {
        preg_match_all('/(?<![\d:.])([01]?\d|2[0-3]):([0-5]\d)(?![\d:])/', $text, $matches, PREG_SET_ORDER);

        return array_map(fn (array $match): string => sprintf('%02d:%s', $match[1], $match[2]), $matches);
    }

    /**
     * The prices in a text: a number next to a currency, or after "price".
     *
     * @return list<float>
     */
    private static function prices(string $text): array
    {
        $number = '(\d{1,3}(?:[ \x{00A0}]\d{3})+(?:[.,]\d+)?|\d+(?:[.,]\d+)?)';
        $prices = [];

        foreach (['/'.$number.'\s*(?:₾|GEL|USD|EUR|\$|€|ლარ\p{L}*|лари|руб\p{L}*)/iu', '/(?:₾|\$|€)\s*'.$number.'/u', '/(?:price|ფასი|ღირს|цена|стоимость)\s*:?\s*'.$number.'/iu'] as $pattern) {
            preg_match_all($pattern, $text, $matches);

            foreach ($matches[1] as $value) {
                $prices[] = round((float) str_replace(',', '.', (string) preg_replace('/[ \x{00A0}]/u', '', $value)), 2);
            }
        }

        return $prices;
    }

    /**
     * The lengths of time in a text, in minutes.
     *
     * @return list<float>
     */
    private static function lengths(string $text): array
    {
        $lengths = [];

        preg_match_all('/(\d+(?:[.,]\d+)?)\s*(minutes?|mins?|წუთ\p{L}*|мин\p{L}*)(?!\p{L})/iu', $text, $minutes);

        foreach ($minutes[1] as $value) {
            $lengths[] = round((float) str_replace(',', '.', $value), 1);
        }

        preg_match_all('/(\d+(?:[.,]\d+)?)\s*(hours?|hrs?|საათ\p{L}*|სთ|час\p{L}*|ч)(?!\p{L})/iu', $text, $hours);

        foreach ($hours[1] as $value) {
            $lengths[] = round((float) str_replace(',', '.', $value) * 60, 1);
        }

        return $lengths;
    }

    /**
     * Whether the value is one of these, or the sum of two or three of them (a visit of several services).
     *
     * @param  list<float>  $set
     */
    private static function reachable(float $value, array $set): bool
    {
        $set = array_slice(array_values(array_unique($set)), 0, 40);

        foreach ($set as $a) {
            if (abs($a - $value) < 0.01) {
                return true;
            }

            foreach ($set as $b) {
                if (abs($a + $b - $value) < 0.01) {
                    return true;
                }

                foreach ($set as $c) {
                    if (abs($a + $b + $c - $value) < 0.01) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Whether a sentence of canned English sits in a reply that should be Georgian or Russian: mostly Latin letters, at least
     * five words, and a third or more of them common English words. Names of services and people are left out first.
     *
     * @param  list<string>  $names
     */
    private function hasEnglishSentence(string $text, array $names): bool
    {
        foreach ($names as $name) {
            if (mb_strlen($name) >= 3) {
                $text = str_ireplace($name, ' ', $text);
            }
        }

        foreach (preg_split('/(?<=[.!?:;])\s+|\n+/u', $text) ?: [] as $sentence) {
            preg_match_all('/(?<![\p{L}])[a-z][a-z’\']*/i', $sentence, $words);
            $words = array_map('strtolower', $words[0]);

            if (count($words) < 5) {
                continue;
            }

            $latin = preg_match_all('/[a-z]/i', $sentence);
            $other = preg_match_all('/[\p{Cyrillic}\p{Georgian}]/u', $sentence);

            if ($latin / max(1, $latin + $other) < 0.7) {
                continue;
            }

            $stops = count(array_filter($words, fn (string $word): bool => in_array($word, self::STOP_WORDS, true)));

            if ($stops >= 3 && $stops / count($words) >= 0.3) {
                return true;
            }
        }

        return false;
    }
}
