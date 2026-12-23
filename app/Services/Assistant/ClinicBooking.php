<?php

namespace App\Services\Assistant;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\BookingAudience;
use App\Enums\HandoffReason;
use App\Exceptions\BookingRefused;
use App\Models\Appointment;
use App\Models\ChatConversation;
use App\Models\Doctor;
use App\Models\Service;
use App\Models\Shop;
use App\Models\TimeOff;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Booking\AppointmentService;
use App\Services\Booking\ClinicSchedule;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\Slot;
use App\Services\Booking\SlotFinder;
use App\Services\Sms\ManageLink;
use App\Support\BookingRules;
use App\Support\Money;
use App\Support\Terms;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * What the assistant does in a clinic's calendar: it offers free times, books, moves and cancels. Claude only says what
 * the patient wants (the "action" of its answer); everything is checked and done here, and the confirmation is written
 * here, never by the model. A chat only ever sees and changes the visits booked from that same chat.
 *
 * @phpstan-type Outcome array{reply: string, handoff: HandoffReason|null, feedback: string|null, times: list<string>, options?: list<array{date: string, time: string, doctor: int|null, name: string}>, told?: bool, nothingOn?: string|null}
 */
class ClinicBooking
{
    /** Most doctors whose working hours are spelled out for Claude. */
    private const MAX_HOURS_DOCTORS = 15;

    /** Most free times Claude is given to choose from. */
    private const MAX_TIMES = 8;

    /** Most free times of one day that are offered. */
    private const MAX_OFFERED = 4;

    /** Most people booked in one message; more is for the team. */
    private const MAX_PEOPLE = 4;

    /** Most services in one visit; more is for the team. */
    private const MAX_EXTRA_SERVICES = 3;

    /** Named together in one request: a group may hold up to this many, though separately booked ones stay capped above. */
    private const MAX_NAMED_SERVICES = 10;

    /** How many days' dates are spelled out for Claude, so it never works out a weekday itself. */
    private const CALENDAR_DAYS = 14;

    /** Words that say a visit was booked, moved or cancelled: only this class may say so. */
    private const CLAIMS = '/ჩაგწერე|ჩაწერილი\s+ხართ|ჩაწერილია|ჩაგინიშნე|(?:დაგი|და|დაგვი)ჯავშნ(?:ილია|ეთ|ე(?!\p{L}))|დადასტურებულია|გადავიტანე|გადატანილია|გავაუქმე|გაუქმებულია'
        .'|\b(?:you(?:’|\'| a)re (?:now )?(?:booked|all set|confirmed)|(?:i|we)(?:’ve|\'ve| have)? (?:booked|cancell?ed|moved|rescheduled)|(?:appointment|visit|booking) (?:is|has been) (?:now )?(?:booked|confirmed|cancell?ed|moved|rescheduled))\b'
        .'|записал[аи]? вас|вас записал|вы записаны|забронировал|запись подтвержден|отменили|перенесли/iu';

    /** Specialties by the stems patients and doctors write them with (Georgian, Latin letters, English, Russian). */
    private const SPECIALTY_WORDS = [
        'dermatolog|დერმატოლოგ|дерматолог|კანის ექიმ',
        'cardiolog|kardiolog|კარდიოლოგ|кардиолог',
        'dentist|stomatolog|სტომატოლოგ|стоматолог|зубн',
        'pediatr|პედიატრ|педиатр',
        'gyn[ae]co|გინეკოლოგ|гинеколог',
        'neurolog|ნევროლოგ|невролог',
        'urolog|უროლოგ|уролог',
        'ophthalm|oculist|ოკულისტ|ოფთალმოლოგ|окулист|офтальмолог',
        'therapist|თერაპევტ|терапевт',
        'psycholog|ფსიქოლოგ|психолог',
    ];

    /** Moving a visit to another time (Georgian, also in Latin letters, English, Russian). */
    private const MOVING = '/გადავიტან|გადატან|გადაიტან|გადმომიტან|გადმოიტან|გადმოვიტან|gadavitan|gadatan|gadaitan|gadmomitan|\b(?:move|reschedul\w*)\b|перенес|перенос/iu';

    /** Words after which a "yes" is not a yes to the offered time ("yes, but another day", "ok, I will think"). */
    private const NOT_YET = '/მაგრამ|ოღონდ|(?<!\p{L})სხვა|ფიქრ|მოგვიანებით|(?<!\p{L})(?:მერე|ჯერ|გვიან|ადრე|magram|oghond|ogond|sxva|skhva|mere|jer|gvian|adre)(?!\p{L})|pikr|fikr|\b(?:but|other|another|later|earlier|think|instead)\b|(?<!\p{L})(?:но|друг\p{L}*|позже|подума\p{L}*)(?!\p{L})/iu';

    /** Asking NOT to cancel. */
    private const KEEP = '/(?<!\p{L})(?:არ|ნუ|აღარ|ar|nu|aghar)\s+(?:\p{L}+\s+)?(?:გა\p{L}*უქმ|ga\p{L}*uqm)|\b(?:do not|don\'?t|never)\s+cancel|(?<!\p{L})не\s+(?:отмен|надо\s+отмен)/iu';

    /** A question about what moving would mean, not a request to move. */
    private const HYPOTHETICAL = '/(?<!\p{L})(?:რომ|თუ|rom|tu|if|если)(?!\p{L})|ჯარიმ|საფასურ|jarim|\b(?:fee|penalty|charge)\b|штраф/iu';

    /** A yes to what was just asked. */
    private const YES = '/(?<![\p{L}])(?:yes|yep|yeah|ok|okay|sure|book it|move it|that one|that works|დიახ|ჰო|ხო|კი|კარგი|diax|diakh|ki|ho|xo|kargi|да|ага|хорошо|давайте)(?![\p{L}])/u';

    /** Whether the client left the day open ("tomorrow or Friday", "next week"), for the message being answered. */
    private bool $loosely = false;

    /** Whether they asked for some other day than the offered ones, for the message being answered. */
    private bool $elsewhen = false;

    /** @var list<string>|null The days such words allow. */
    private ?array $fitting = null;

    public function __construct(private SlotFinder $slots, private AppointmentService $appointments, private PatientChoice $choices) {}

    /**
     * Whether patients can book here at all: booking is on and someone takes bookings for some service.
     */
    public function isOpen(Shop $shop): bool
    {
        return BookingRules::for($shop)->enabled && $this->bookableDoctors()->isNotEmpty();
    }

    /** Language codes the assistant is told in words. */
    private const LANGUAGES = ['ka' => 'Georgian', 'en' => 'English', 'ru' => 'Russian', 'tr' => 'Turkish', 'uk' => 'Ukrainian', 'de' => 'German', 'fr' => 'French', 'az' => 'Azerbaijani', 'hy' => 'Armenian', 'ar' => 'Arabic'];

    /** The most of a doctor's bio the assistant is given. */
    private const BIO_LENGTH = 300;

    /** How many days with free times are named for each doctor. */
    private const NEXT_FREE_DAYS = 3;

    /**
     * Who the doctors are and what they do, for the (cached) instructions: specialty, languages, experience, a short bio and
     * every service with that doctor's own price, time and note. Only doctors who take bookings; the assistant answers
     * questions about a doctor from this and nothing else.
     */
    public function doctorLines(Shop $shop): string
    {
        $doctors = $this->bookableDoctors();
        $lines = $this->doctorEntries($doctors, $shop);
        $specialties = $doctors->pluck('specialty')->filter(fn (mixed $specialty): bool => filled($specialty))->map(fn (mixed $specialty): string => trim((string) $specialty))->unique()->values();

        if ($lines === '') {
            return '';
        }

        return $lines."\nSpecialties that exist here: ".($specialties->isEmpty() ? 'none are written down' : $specialties->implode(', ')).'. Name or offer no other specialty (never invent one).';
    }

    /**
     * @param  Collection<int, Doctor>  $doctors
     */
    private function doctorEntries(Collection $doctors, Shop $shop): string
    {
        return $doctors->map(function (Doctor $doctor) use ($shop): string {
            $facts = array_filter([
                filled($doctor->specialty) ? "specialty: {$doctor->specialty}" : null,
                $this->languagesOf($doctor) !== '' ? 'speaks: '.$this->languagesOf($doctor) : null,
                $doctor->experience_years !== null ? "{$doctor->experience_years} years of experience" : null,
                filled($doctor->bio) ? 'about: '.mb_strimwidth(trim((string) preg_replace('/\s+/u', ' ', (string) $doctor->bio)), 0, self::BIO_LENGTH, '…') : null,
            ]);
            $services = $doctor->services->where('is_active', true)->map(function (Service $service) use ($doctor, $shop): string {
                $text = self::priceText($doctor->priceFor($service), (bool) $service->price_from, $shop, $doctor->wasPriceFor($service));

                return "{$service->name} ({$text}, {$doctor->durationFor($service)} min".($doctor->noteFor($service) !== null ? '; '.$doctor->noteFor($service) : '').')';
            })->implode(', ');

            return '- '.$doctor->name.($facts === [] ? '' : ' ('.implode('; ', $facts).')').': '.$services;
        })->implode("\n");
    }

    /**
     * A price as the assistant is told it: "free" for nothing (never "0 ₾"), "from" only for a starting price. With a
     * sale, $was is the regular price.
     */
    public static function priceText(?int $price, bool $from, Shop $shop, ?int $was = null): string
    {
        $text = match (true) {
            $price === null => 'price on request',
            $price === 0 => 'free (no charge)',
            $from => 'from '.Money::format($price, 'en', $shop->currency()).($shop->isAppointments() ? ' (a starting price)' : ''),
            $shop->isAppointments() => Money::format($price, 'en', $shop->currency()).' (fixed price)',
            default => Money::format($price, 'en', $shop->currency()),
        };

        return $was === null ? $text : $text.' ON SALE now (regular price '.Money::format($was, 'en', $shop->currency()).')';
    }

    private function languagesOf(Doctor $doctor): string
    {
        return collect($doctor->languages ?? [])->map(fn (string $code): string => self::LANGUAGES[$code] ?? $code)->implode(', ');
    }

    /**
     * Each bookable doctor's next days with a free time for patients (with their shortest service): said with the message,
     * since it changes all day.
     */
    public function nextFreeDays(Shop $shop): string
    {
        $doctors = $this->bookableDoctors();

        if ($doctors->isEmpty() || ! BookingRules::for($shop)->enabled) {
            return '';
        }

        $today = ClinicTime::today($shop);
        $last = ClinicTime::addDays($today, min(BookingRules::for($shop)->daysAhead, 27));
        $schedule = ClinicSchedule::load($shop, $today, $last);
        $dates = ClinicTime::dates($today, $last);

        $lines = $doctors->map(function (Doctor $doctor) use ($schedule, $dates): string {
            $own = $schedule->doctor($doctor->id);
            $service = $doctor->services->where('is_active', true)->sortBy(fn (Service $one): int => $doctor->durationFor($one))->first();
            $free = [];

            foreach ($dates as $date) {
                if ($service !== null && $own !== null && $this->slots->slots($schedule, $service, $own, $date, BookingAudience::Patient) !== []) {
                    $free[] = $date;
                }

                if (count($free) >= self::NEXT_FREE_DAYS) {
                    break;
                }
            }

            return "- {$doctor->name}: ".($free === [] ? 'no free days soon' : implode(', ', $free));
        });

        return "Next days with free times, by doctor:\n".$lines->implode("\n")."\n";
    }

    /**
     * When each doctor works over the next week, with days off and time away: the hours, not the free times, so a
     * patient asking "does he work on Saturdays?" gets a true answer.
     */
    public function workingHours(Shop $shop): string
    {
        $doctors = $this->bookableDoctors()->take(self::MAX_HOURS_DOCTORS);

        if ($doctors->isEmpty() || ! BookingRules::for($shop)->enabled) {
            return '';
        }

        $today = ClinicTime::today($shop);
        $dates = ClinicTime::dates($today, ClinicTime::addDays($today, 6));
        $schedule = ClinicSchedule::load($shop, $today, end($dates));

        $lines = $doctors->map(function (Doctor $doctor) use ($schedule, $dates, $shop): string {
            $own = $schedule->doctor($doctor->id);
            $weekdays = [];
            $away = [];

            foreach ($dates as $date) {
                $shifts = $own === null ? [] : $schedule->shifts($own, $date);
                $weekday = CarbonImmutable::parse($date, 'UTC')->dayOfWeekIso;
                $weekdays[$weekday] = $shifts === [] ? 'off' : collect($shifts)->map(fn (array $shift): string => ClinicTime::local($shop, $shift[0])->format('H:i').'-'.ClinicTime::local($shop, $shift[1])->format('H:i'))->implode(', ');

                if ($shifts !== [] && ($schedule->clinicClosed($shifts[0][0], $shifts[0][1]) || $schedule->doctorAway($own->id, $shifts[0][0], $shifts[0][1]))) {
                    $away[] = substr($this->day($date, 'en'), 0, 3).' '.substr($date, 8);
                }
            }

            ksort($weekdays);
            $groups = [];

            foreach ($weekdays as $weekday => $hours) {
                $name = CarbonImmutable::parse('2026-12-14', 'UTC')->addDays($weekday - 1)->locale('en')->isoFormat('ddd');
                $last = array_key_last($groups);

                if ($last !== null && $groups[$last]['hours'] === $hours && $groups[$last]['to'] === $weekday - 1) {
                    $groups[$last]['to'] = $weekday;
                    $groups[$last]['end'] = $name;
                } else {
                    $groups[] = ['hours' => $hours, 'to' => $weekday, 'start' => $name, 'end' => $name];
                }
            }

            $text = collect($groups)->map(fn (array $group): string => ($group['start'] === $group['end'] ? $group['start'] : "{$group['start']}-{$group['end']}")." {$group['hours']}")->implode('; ');

            return "- {$doctor->name}: {$text}".($away === [] ? '' : '; away or clinic closed on '.implode(', ', $away));
        });

        return "Weekly working hours by doctor (these are the hours, not free times; every weekday is listed, \"off\" means not working; ask for free times with \"find_times\"):\n".$lines->implode("\n")."\n";
    }

    /**
     * The days the whole clinic is closed from today on (holidays, rest days), the year's and further: nothing can be
     * booked on them, whatever the doctors' weekly hours say.
     */
    public function closedDays(Shop $shop): string
    {
        $today = ClinicTime::today($shop);
        $lines = [];

        foreach (TimeOff::query()->whereNull('doctor_id')->where('ends_at', '>', ClinicTime::at($shop, $today))->orderBy('starts_at')->limit(60)->get() as $off) {
            $from = max(ClinicTime::date($shop, $off->starts_at), $today);
            $end = ClinicTime::local($shop, $off->ends_at);
            $whole = $off->starts_at->equalTo(ClinicTime::at($shop, ClinicTime::date($shop, $off->starts_at))) && $end->format('H:i') === '00:00';
            $to = $whole ? ClinicTime::addDays($end->toDateString(), -1) : $end->toDateString();
            $when = $from === $to ? $this->day($from, 'en')." {$from}" : "{$from} to {$to}";
            $part = $whole ? '' : ' (part of the day: '.ClinicTime::local($shop, $off->starts_at)->format('H:i').'-'.$end->format('H:i').')';
            $why = filled($off->note) ? ': '.trim((string) $off->note) : '';
            $lines[] = "- {$when}{$part}{$why}";
        }

        return $lines === [] ? '' : "The whole clinic is CLOSED on these days (no visits can be booked or kept; if a patient asks about one, say the clinic is closed that day and offer another day):\n".implode("\n", $lines)."\n";
    }

    /**
     * Said with every message (not cached): the dates booking is open for, and this chat's own upcoming visits.
     */
    public function note(ChatConversation $conversation, Shop $shop, string $locale, string $latest = ''): string
    {
        $today = ClinicTime::today($shop);
        $last = ClinicTime::addDays($today, BookingRules::for($shop)->daysAhead);
        $calendar = collect(ClinicTime::dates($today, min($last, ClinicTime::addDays($today, self::CALENDAR_DAYS - 1))))
            ->map(fn (string $date): string => "{$date} = {$this->day($date, 'en')}".($locale !== 'en' ? " ({$this->day($date, $locale)})" : ''))
            ->implode('; ');
        $visits = $this->visits($conversation)->values()->map(function (Appointment $visit, int $index) use ($shop): string {
            $at = ClinicTime::local($shop, $visit->starts_at);

            return ($index + 1).". {$at->toDateString()} {$at->format('H:i')}, {$visit->service_name}, {$visit->doctor?->name}"
                .($visit->status === AppointmentStatus::Pending ? ' (waiting for the clinic to confirm)' : '');
        });

        $tomorrow = ClinicTime::addDays($today, 1);
        $after = ClinicTime::addDays($today, 2);

        return "Today is {$this->day($today, 'en')} ({$today}); tomorrow is {$this->day($tomorrow, 'en')} ({$tomorrow}); the day after tomorrow (\"ზეგ\", \"zeg\", \"послезавтра\") is {$this->day($after, 'en')} ({$after}), never tomorrow: use exactly these dates and weekdays, never work out a weekday yourself and never correct yourself in a reply (no \"wait\", \"actually\", \"sorry, tomorrow is\").\n"
            ."Patients can book up to {$last} (say \"bookings are open until {$last}\" when they ask for a later date). Dates: {$calendar}.\n"
            .$this->workingHours($shop)
            .$this->closedDays($shop)
            .$this->nextFreeDays($shop)
            .$this->namedDays($latest, $today)
            .($visits->isEmpty() ? 'Visits booked from this chat: none. There is nothing here to cancel or move: if they mean a visit booked some other way, hand off with "requested" at once (do not ask them its date); if they are only giving up on booking now, say that is fine.' : "Visits booked from this chat (already done):\n".$visits->implode("\n")."\nTheir name and mobile number are known from these: never ask for them again.");
    }

    /**
     * The day the patient just named, worked out by the app: the quick model mixes days up, above all in Latin letters
     * ("samshabats" is Tuesday, not Saturday; "zeg" is not tomorrow).
     */
    private function namedDays(string $text, string $today): string
    {
        $read = SpokenDay::read($text, $today);
        $say = fn (string $date): string => $this->day($date, 'en')." ({$date})";
        $days = array_filter([
            $read['dates'] === [] ? null : 'they mean '.implode(' or ', array_map($say, $read['dates'])),
            $read['from'] === null ? null : 'they mean from '.$say($read['from']).($read['to'] === null ? ' on' : ' to '.$say($read['to'])),
            $read['from'] !== null || $read['to'] === null ? null : 'they mean no later than '.$say($read['to']),
            $read['dates'] === [] && SpokenDay::asksForAnother($text) ? 'they ask for some OTHER day than the ones talked about and do not say which ("sxva dges" is "another day", it does not say today): look up free times, say nothing about today' : null,
            $read['not'] === [] ? null : 'they do NOT want '.implode(' or ', array_map($say, $read['not'])),
        ]);

        $halves = collect(SpokenTime::halfHours($text))->map(fn (string $time, string $said): string => "\"{$said}\" is {$time} (half of that hour, so half past the hour before)");

        return ($days === [] ? '' : 'The day in the latest message, worked out by the app (always right: never read it as another day): '.implode('; ', $days).".\n")
            .($halves->isEmpty() ? '' : 'Times in the latest message: '.$halves->implode('; ').".\n");
    }

    /**
     * Does what Claude's answer asks for.
     *
     * With "feedback", Claude is asked once more (it is told what happened) and "reply" is only the fallback wording;
     * without it, "reply" is what the patient gets.
     *
     * @param  array<string, mixed>  $action
     * @return Outcome
     */
    public function perform(array $action, ChatConversation $conversation, Shop $shop, string $locale): array
    {
        return $this->everyday($this->carryOut($action, $conversation, $shop, $locale), $shop);
    }

    /**
     * An appointments business says specialist, client and "we" where a clinic says doctor, patient and clinic: the words
     * Claude is told and the words the client reads (English, Georgian and Russian). A clinic's outcome is returned as it is.
     *
     * @param  Outcome  $outcome
     * @return Outcome
     */
    private function everyday(array $outcome, Shop $shop): array
    {
        $terms = Terms::forShop($shop);

        if (! $terms->isActive()) {
            return $outcome;
        }

        $russian = ['Клиника его подтвердит.' => 'Мы его подтвердим.', 'врач' => 'специалист'];

        $outcome['reply'] = strtr($terms->apply($outcome['reply']), $russian);
        $outcome['feedback'] = $outcome['feedback'] === null ? null : $terms->apply($outcome['feedback']);

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $action
     * @return Outcome
     */
    private function carryOut(array $action, ChatConversation $conversation, Shop $shop, string $locale): array
    {
        $type = $this->field($action, 'type');
        $number = is_int($action['visit'] ?? null) ? $action['visit'] : 0;
        $visit = $number > 0 ? $this->visits($conversation)->values()->get($number - 1) : null;
        $latest = $this->latestClientText($conversation);
        $date = $this->wantedDate($type, $this->date($this->field($action, 'date')), $conversation, $latest, $shop);
        $time = $this->time($this->field($action, 'time'));

        // "ხუთის ნახევარზე" is 16:30; the model reads it as 17:30.
        if (in_array($type, ['book', 'find_times', 'move'], true)) {
            $time = SpokenTime::halfHourStart($latest, $time) ?? $time ?? $this->newClockTime($conversation, $shop, $latest);
            $time = $time === null ? null : $this->asOpenHour($shop, $date, $time, $latest);
        }

        // Moving a visit never depends on how the model filled the action: a "yes" to another time for a visit moves that visit,
        // it does not book a second one beside it.
        if (in_array($type, ['book', 'find_times', 'move'], true) && ! $this->isForSomethingElse($action, $visit ?? $this->movingVisit($conversation, $latest), $latest)
            && ($moving = $visit ?? $this->movingVisit($conversation, $latest)) !== null) {
            $agreed = str_contains($latest, '?') ? [] : $this->agreedOffer($conversation, $latest, $shop);
            $named = SpokenTime::clockTime($latest);

            if (count($agreed) === 1 && ($named === null || $named === $agreed[0]['time']) && ($visit === null || $type !== 'book' || $this->movingVisit($conversation, $latest) !== null)) {
                [$visit, $type, $date, $time] = [$moving, 'move', $agreed[0]['date'], $agreed[0]['time']];
            } elseif ($visit === null) {
                $visit = $moving;
                $type = $type === 'book' ? 'move' : $type;
            }
        }

        // "Yes", "the first one", "the 11:30 one", "the later one" answer the times that were offered last: the date and time come from them.
        if (($date === null || $time === null) && in_array($type, ['book', 'find_times', 'move'], true)) {
            $agreed = $this->agreedOffer($conversation, $latest, $shop);

            // A pointer that still fits several of the offered times: ask once, with the short list.
            if (count($agreed) > 1 && $type !== 'find_times') {
                return $this->askWhich($agreed, $locale);
            }

            if (count($agreed) === 1) {
                $date = $agreed[0]['date'];
                $time = $agreed[0]['time'];
                $action = $type === 'find_times' && $visit === null ? $this->withContactFromMessage($action, $conversation) : $action;
                $type = match (true) {
                    $type !== 'find_times' || str_contains($latest, '?') => $type,
                    $visit !== null => 'move',
                    $this->field($action, 'name') !== '' && $this->field($action, 'phone') !== '' => 'book',
                    default => $type,
                };
            }
        }

        // "Can we move it to 16:00?" names no day: the visit stays on its own day.
        if ($visit !== null && $date === null && $time !== null && in_array($type, ['find_times', 'move'], true) && ! $visit->starts_at->isPast()) {
            $date = ClinicTime::date($shop, CarbonImmutable::instance($visit->starts_at));
        }

        // "If I moved it to 16:00, is there a fee?" is a question: the time is looked up, nothing is moved.
        if ($type === 'move' && str_contains($latest, '?') && preg_match(self::HYPOTHETICAL, $latest) === 1) {
            $type = 'find_times';
        }

        // A yes to several offered times: ask which of those very times, never a new list that contradicts the first.
        if (in_array($type, ['book', 'find_times'], true) && ($pending = $this->unanswered($conversation, $latest, $shop)) !== []) {
            return $this->askWhich($pending, $locale);
        }

        $window = ['from' => $this->time($this->field($action, 'not_before')), 'to' => $this->time($this->field($action, 'not_after'))];

        // The part of the day the client named is read from their own words too, when the model left it out (Georgian "საღამოს", "6-ის შემდეგ").
        if ($window['from'] === null && $window['to'] === null && $time === null && $type === 'find_times') {
            $window = self::windowIn($latest);
        }

        if ($type === 'cancel') {
            $visit ??= $this->visits($conversation)->count() === 1 ? $this->visits($conversation)->first() : null;

            if ($visit === null && $this->recentlyCancelled($conversation)) {
                return $this->done($this->say('already_cancelled', $locale));
            }

            // "Do not cancel" and "if I cancel, is there a fee?" cancel nothing, whatever the model made of them.
            if ($visit !== null && (preg_match(self::KEEP, $latest) === 1 || (str_contains($latest, '?') && preg_match(self::HYPOTHETICAL, $latest) === 1))) {
                $at = ClinicTime::local($shop, $visit->starts_at);

                return $this->retry('Nothing was cancelled: they said not to cancel, or only asked about cancelling. The visit stays. Answer what they asked from the facts (hand off with "unsure" when the answer is not there); do not say it is cancelled.',
                    $this->say('kept', $locale, ['service' => (string) $visit->service_name, 'date' => $this->day($at->toDateString(), $locale), 'time' => $at->format('H:i')]));
            }

            return $this->cancel($visit, $date, $time, $shop, $locale);
        }

        // One message that gives the exact time together with a name and a number is a request to book, not a question.
        // The model sometimes leaves the name and number out of the action it filled for such a message: they are read from the words.
        if ($type === 'find_times' && $visit === null && $date !== null && $time !== null) {
            $action = $this->withContactFromMessage($action, $conversation);
            $another = $this->visits($conversation)->isNotEmpty() && SpokenTime::asksForOneMore($latest);

            if ($another || $this->bookingAsked($action, $conversation)) {
                $type = 'book';
            }
        }

        if ($type === 'correct') {
            return $this->correct($visit, $action, $conversation, $shop, $locale);
        }

        // What they wrote earlier in this chat is never asked for again.
        if ($type === 'book') {
            $action = $this->withContactFromChat($action, $conversation);
        }

        if ($type === 'move' && $visit === null) {
            return $this->retry('Nothing was moved: that number is not one of the visits booked from this chat. If they mean a visit that is not listed, say the team will help with it.', $this->say('not_found', $locale));
        }

        // A visit being moved keeps its service.
        $service = $visit?->service_id !== null && $type !== 'book'
            ? Service::query()->find($visit->service_id)
            : $this->named(Service::query()->where('is_active', true)->get()->toBase(), $this->field($action, 'service'));

        // The model sometimes leaves the service empty, or writes it in other words, once the patient has moved on to their name
        // and number: the service the times were offered for is still the one they mean, unless they just named another.
        if (! $service instanceof Service && ! $this->saysWordOf($this->field($action, 'service'), $latest)) {
            $offered = Cache::get($this->offerKey($conversation));
            $service = is_array($offered) && isset($offered['service']) ? Service::query()->where('is_active', true)->find($offered['service']) : null;
        }

        if (! $service instanceof Service) {
            return $this->retry('Nothing was done: no service has that name. Ask which service they want, using the names in the list.', $this->say('which_service', $locale));
        }

        if ($visit === null && ($alike = $this->alikeServices($service, $action, $conversation)) !== []) {
            $lines = array_map(fn (Service $one): string => $one->name.' ('.self::priceText($one->currentPrice(), (bool) $one->price_from, $shop).", {$one->duration_minutes} min)", $alike);

            return $this->retry('Nothing was booked or looked up: what they asked for fits several services: '.implode('; ', $lines).'. Ask in one short sentence which one they want, naming them with their prices. Say nothing about free times yet.', $this->say('which_service', $locale));
        }

        if (! $this->bookableDoctors()->contains(fn (Doctor $doctor): bool => $doctor->offers($service))) {
            return $this->toTeam($this->say('team_books', $locale));
        }

        $wanted = $this->field($action, 'doctor');
        $doctor = $wanted === '' ? $this->doctorOfAskedSpecialty($conversation, $service) : $this->named($this->bookableDoctors(), $wanted);

        if ($wanted !== '' && (! $doctor instanceof Doctor || ! $doctor->offers($service))) {
            return $this->offer($shop, $service, null, $date, $time, $visit, $locale, why: "No doctor called \"{$wanted}\" takes bookings for this service; say so and offer these times with the doctors who do.");
        }

        $extras = [];

        if ($type !== 'move') {
            $names = collect(is_array($action['also_services'] ?? null) ? $action['also_services'] : [])->filter(fn (mixed $name): bool => is_string($name) && trim($name) !== '')->map(fn (string $name): string => trim($name))->values();
            $all = Service::query()->where('is_active', true)->get()->toBase();

            foreach ($names->take(self::MAX_NAMED_SERVICES) as $name) {
                $extra = $this->named($all, $name);

                if (! $extra instanceof Service) {
                    return $this->retry("Nothing was done: no service is called \"{$name}\". Tell them which of the listed services you could not match and ask which they mean; nothing is dropped silently.", $this->say('which_service', $locale));
                }

                if (! $this->wasReplaced($extra, $service, $conversation)) {
                    $extras[] = $extra;
                }
            }

            [$extras, $action['also_visits']] = $this->withBackToBack($extras, $action, $service, $doctor, $date, $time);

            // Asked for one by one, but the business offers exactly these as a group: one visit, at the group's price.
            $group = $extras === [] ? null : $this->groupOf([$service, ...$extras], $doctor);

            if ($group instanceof Service) {
                $service = $group;
                $extras = [];
            }

            $extras = array_slice($extras, 0, self::MAX_EXTRA_SERVICES);

            if ($extras !== [] && $this->doctorsFor([$service, ...$extras], $doctor)->isEmpty()) {
                return $this->retry('Nothing was booked: no single specialist does all of these services'.($doctor !== null ? ' (or the one asked for does not)' : '').'. Say so honestly. Offer to book the first service now and ask about the other separately, or say the team can arrange it (then hand off with "requested"). Never say they are booked.', $this->say('team_books', $locale));
            }
        }

        // Someone who already has the most visits allowed is told so at once, not after choosing one of the free times.
        if ($type === 'find_times' && $visit === null && $this->otherPeople($action) === [] && preg_match(self::MOVING, $latest) !== 1
            && $this->visits($conversation)->count() >= BookingRules::for($shop)->maxUpcoming) {
            return $this->tooMany($conversation, $shop, $locale);
        }

        $outcome = match ($type) {
            'book' => $this->bookEach($action, $conversation, $shop, $locale, fn (): array => $this->book($action, $conversation, $shop, $service, $doctor, $date, $time, $locale, $extras), $date),
            'move' => $this->move($visit, $conversation, $shop, $service, $doctor, $date, $time, $locale),
            default => $this->offer($shop, $service, $doctor, $date, $time, $visit, $locale, extras: $extras, window: $window, people: 1 + count($this->otherPeople($action))),
        };

        // A number that is no mobile number is said at once, not after they have chosen a time.
        if ($type === 'find_times' && $outcome['feedback'] !== null && $this->badPhoneIn($action, $latest)) {
            $outcome['feedback'] .= "\nThe phone number they wrote is not a complete mobile number: also ask them, in one short sentence, to write the number again.";
            $outcome['reply'] .= ' '.$this->say('bad_phone', $locale);
        }

        // What was just offered is what a later "yes" or "the second one" refers to.
        if (isset($outcome['options'])) {
            Cache::put($this->offerKey($conversation), ['service' => $service->id, 'options' => $outcome['options'], 'visit' => $visit?->id], now()->addDay());
        }

        return $outcome;
    }

    /**
     * The clock time in digits the model left out of the action, unless a visit from this chat already starts then (the
     * words are about that visit).
     */
    private function newClockTime(ChatConversation $conversation, Shop $shop, string $latest): ?string
    {
        $time = SpokenTime::clockTime($latest);

        return $time !== null && $this->visits($conversation)->contains(fn (Appointment $visit): bool => ClinicTime::local($shop, $visit->starts_at)->format('H:i') === $time) ? null : $time;
    }

    /**
     * "7:30" as the client wrote it is half past seven in the evening where nobody works that early: the hour is moved to the
     * afternoon, unless they said it is the morning. From eight on, only when someone works at the later hour.
     */
    private function asOpenHour(Shop $shop, ?string $date, string $time, string $latest): string
    {
        $hour = (int) substr($time, 0, 2);
        $later = sprintf('%02d:%s', $hour + 12, substr($time, 3));

        if ($hour < 1 || $hour > 11 || ! in_array($later, SpokenTime::asAfternoon($latest), true)
            || preg_match('/დილ|(?<!\p{L})dil|\d\s?a\.?m(?!\p{L})|morning|утр/iu', $latest) === 1) {
            return $time;
        }

        $day = max($date ?? '', ClinicTime::today($shop));
        $until = $date === null ? ClinicTime::addDays($day, 6) : $day;
        $schedule = ClinicSchedule::load($shop, $day, $until);
        $works = fn (string $clock): bool => collect(ClinicTime::dates($day, $until))->contains(fn (string $one): bool => $this->bookableDoctors()
            ->contains(fn (Doctor $doctor): bool => collect(($own = $schedule->doctor($doctor->id)) === null ? [] : $schedule->shifts($own, $one))
                ->contains(fn (array $shift): bool => $shift[0]->lessThanOrEqualTo(ClinicTime::at($shop, $one, $clock)) && $shift[1]->greaterThan(ClinicTime::at($shop, $one, $clock)))));

        return ! $works($time) && ($hour <= 7 || $works($later)) ? $later : $time;
    }

    /**
     * The services the client's words fit equally well ("a massage" when there is a relaxing and a deep one), with the one
     * the model picked among them, or [] when nothing has to be asked: nobody has named what sets the picked one apart, neither
     * the client nor the business, in this chat.
     *
     * @param  array<string, mixed>  $action
     * @return list<Service>
     */
    private function alikeServices(Service $picked, array $action, ChatConversation $conversation): array
    {
        if (($action['also_services'] ?? []) !== [] || is_array(Cache::get($this->offerKey($conversation)))) {
            return [];
        }

        $messages = collect($conversation->currentMessages());
        $stems = fn (string $text): array => collect(preg_split('/[^\p{L}]+/u', mb_strtolower($text)) ?: [])->filter(fn (string $word): bool => mb_strlen($word) >= 4)->map(fn (string $word): string => mb_substr($word, 0, 4))->unique()->values()->all();
        $said = $stems($messages->pluck('text')->implode(' '));
        $asked = $stems($messages->reject(fn (array $message): bool => (bool) ($message['fromShop'] ?? false))->pluck('text')->implode(' '));
        $words = $stems($picked->name);
        $shared = array_values(array_intersect($words, $asked));

        if ($shared === [] || array_diff($words, $said) === []) {
            return [];
        }

        $alike = Service::query()->where('is_active', true)->orderBy('name')->get()->filter(fn (Service $one): bool => array_values(array_intersect($stems($one->name), $asked)) === $shared || $one->is($picked));

        // One of them is exactly what they said ("a manicure" when there is also "manicure with gel"): that is the one.
        if ($alike->count() < 2 || $alike->count() > 3 || $alike->contains(fn (Service $one): bool => ! $one->is($picked) && array_diff($stems($one->name), $asked) === [])) {
            return [];
        }

        return $alike->values()->all();
    }

    /**
     * Whether the client gave up this service for the other one ("no, gel polish instead"): they named it only before the
     * message that says so. The model sometimes keeps it as a second service.
     */
    private function wasReplaced(Service $old, Service $new, ChatConversation $conversation): bool
    {
        $texts = collect($conversation->currentMessages())->reject(fn (array $message): bool => (bool) ($message['fromShop'] ?? false))->map(fn (array $message): string => (string) ($message['text'] ?? ''))->values();
        $changed = $texts->search(fn (string $text): bool => preg_match('/^\s*(?:უი\s*,?\s*)?(?:არა|ara|no|нет)(?!\p{L})|ნაცვლად|(?<!\p{L})მაგივრად|nacvlad|magivrad|\binstead\b|вместо/iu', $text) === 1
            && $this->saysWordOf($new->name, $text) && ! $this->saysWordOf($old->name, $text) && ! SpokenTime::saysAsWell($text));

        return $changed !== false && $changed > 0
            && $texts->take($changed)->contains(fn (string $text): bool => $this->saysWordOf($old->name, $text))
            && ! $texts->slice($changed)->contains(fn (string $text): bool => $this->saysWordOf($old->name, $text));
    }

    /**
     * Whether the client's words hold a word of this service name (by its first letters, whatever its ending).
     */
    private function saysWordOf(string $service, string $text): bool
    {
        $text = mb_strtolower($text);

        return collect(preg_split('/[^\p{L}]+/u', mb_strtolower($service)) ?: [])
            ->contains(fn (string $word): bool => mb_strlen($word) >= 4 && str_contains($text, mb_substr($word, 0, 4)));
    }

    /**
     * Visits the model gave a time of their own although they start exactly when the one before ends are one visit with
     * several services: booked together, with one confirmation and the total.
     *
     * @param  list<Service>  $extras
     * @param  array<string, mixed>  $action
     * @return array{0: list<Service>, 1: list<array<string, mixed>>}
     */
    private function withBackToBack(array $extras, array $action, Service $service, ?Doctor $doctor, ?string $date, ?string $time): array
    {
        $visits = array_values(array_filter(is_array($action['also_visits'] ?? null) ? $action['also_visits'] : [], is_array(...)));

        if ($visits === [] || $extras !== [] || $date === null || $time === null) {
            return [$extras, $visits];
        }

        $all = Service::query()->where('is_active', true)->get()->toBase();
        $services = [$service];
        $minutes = fn (string $clock): int => (int) substr($clock, 0, 2) * 60 + (int) substr($clock, 3);

        foreach ($visits as $visit) {
            $next = $this->named($all, $this->field($visit, 'service'));
            $start = $this->time($this->field($visit, 'time'));
            $sameDay = in_array($this->field($visit, 'date'), ['', $date], true);
            $sameDoctor = $this->field($visit, 'doctor') === '' || $this->field($visit, 'doctor') === $doctor?->name;
            $specialist = $next instanceof Service ? $this->doctorsFor([...$services, $next], $doctor)->first() : null;

            if ($start === null || ! $sameDay || ! $sameDoctor || ! $specialist instanceof Doctor
                || $minutes($start) - $minutes($time) !== collect($services)->sum(fn (Service $one): int => $specialist->durationFor($one))) {
                return [$extras, $visits];
            }

            $services[] = $next;
        }

        return [array_slice($services, 1), []];
    }

    /**
     * Whether this message brings a phone number that cannot be a mobile number ("phone 12345").
     *
     * @param  array<string, mixed>  $action
     */
    private function badPhoneIn(array $action, string $text): bool
    {
        $given = $this->field($action, 'phone');

        if ($given === '' && preg_match('/(?:phone|number|\btel\b|ტელ|ნომერ|nomer|тел|номер)[^\d+]{0,15}(\+?\d[\d \-]{2,}\d)/iu', $text, $match) === 1) {
            $given = $match[1];
        }

        $digits = preg_replace('/\D/', '', $given) ?? '';

        return $digits !== '' && str_contains((string) preg_replace('/\D/', '', $text), $digits) && PhoneNormalizer::normalizeMobile($given) === null;
    }

    /**
     * The model's own words never claim a booking: a reply that does, when nothing of this chat backs it up, is replaced.
     */
    public function withoutClaim(?string $reply, ChatConversation $conversation, Shop $shop, string $locale): ?string
    {
        if ($reply === null || ! $this->claims($reply)) {
            return $reply;
        }

        $booked = $this->visits($conversation)->map(fn (Appointment $visit): string => ClinicTime::local($shop, $visit->starts_at)->format('H:i'))->all();

        // Telling a patient about the visit they do have is fine.
        return $booked !== [] && $this->onlyTimes($reply, $booked) ? $reply : $this->say('not_booked', $locale);
    }

    public function claims(string $reply): bool
    {
        return preg_match(self::CLAIMS, $reply) === 1;
    }

    /**
     * The times (HH:MM) of the visits booked from this chat that are still to come.
     *
     * @return list<string>
     */
    public function visitTimes(ChatConversation $conversation, Shop $shop): array
    {
        return $this->visits($conversation)->map(fn (Appointment $visit): string => ClinicTime::local($shop, $visit->starts_at)->format('H:i'))->values()->all();
    }

    /**
     * Whether every clock time the reply names is one of these.
     *
     * @param  list<string>  $times
     */
    public function onlyTimes(string $reply, array $times): bool
    {
        preg_match_all('/(?<!\d)([01]?\d|2[0-3]):([0-5]\d)(?!\d)/', $reply, $matches, PREG_SET_ORDER);

        return collect($matches)->every(fn (array $match): bool => in_array(sprintf('%02d:%s', $match[1], $match[2]), $times, true));
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  list<Service>  $extras  Further services of the same visit, booked one after another
     * @return Outcome
     */
    private function book(array $action, ChatConversation $conversation, Shop $shop, Service $service, ?Doctor $doctor, ?string $date, ?string $time, string $locale, array $extras = []): array
    {
        if ($date === null || $time === null) {
            return $this->offer($shop, $service, $doctor, $date, $time, null, $locale, extras: $extras, people: 1 + count($this->otherPeople($action)));
        }

        [$doctor, $refusal] = $this->chosen($conversation, $shop, $service, $doctor, $date, $time, null, $locale, $extras);

        if ($refusal !== null) {
            return $refusal;
        }

        $written = $this->latestClientText($conversation);
        $contactName = PatientName::asWritten(PatientName::clean($this->field($action, 'name')), $written);
        $contactName = $this->capitalised($contactName);
        $name = mb_substr($this->field($action, 'visit_for_name') !== '' ? PatientName::asWritten(PatientName::clean($this->field($action, 'visit_for_name')), $written) : $contactName, 0, 120);
        $rawPhone = $this->field($action, 'phone');
        $phone = PhoneNormalizer::normalizeMobile($rawPhone);

        if ($phone === null && preg_replace('/\D/', '', $rawPhone) !== '') {
            return $this->done($this->say('bad_phone', $locale));
        }

        if ($name === '' || $phone === null) {
            return $this->done($this->say(match (true) {
                $name !== '' => 'need_phone',
                $phone !== null => 'need_name',
                default => 'need_contact',
            }, $locale));
        }

        $start = ClinicTime::at($shop, $date, $time);

        if (($others = $this->otherPeople($action)) !== []) {
            return $this->bookPeople($action, $conversation, $shop, $service, $doctor, $start, $name, $phone, $others, $extras, $locale);
        }

        // A retried job, or a second "yes": the visit is already there, so it is only confirmed again.
        $existing = fn (): ?Appointment => $this->visits($conversation)->first(fn (Appointment $visit): bool => $visit->service_id === $service->id && $visit->starts_at->equalTo($start));

        if (($booked = $existing()) !== null) {
            // The same visit with another number is a correction ("I wrote the number wrong"), not a second booking.
            if ($booked->patient_phone !== $phone && str_contains((string) preg_replace('/\D/', '', $written), substr((string) preg_replace('/\D/', '', $phone), -9))) {
                return $this->correct($booked, ['phone' => $phone], $conversation, $shop, $locale);
            }

            return $this->done($this->confirmations($this->chain($conversation, $booked, count($extras)), $shop, $locale));
        }

        // Counted per chat too: giving another phone number does not allow more visits.
        if ($this->visits($conversation)->count() + count($extras) >= BookingRules::for($shop)->maxUpcoming) {
            return $this->tooMany($conversation, $shop, $locale);
        }

        if ($this->overlapsOwnVisit($conversation, $name, $service, $doctor, $start)) {
            return $this->done($this->say('busy', $locale));
        }

        if ($extras !== []) {
            return $this->bookTogether($conversation, $shop, [$service, ...$extras], $doctor, $start, $name, $phone, $locale);
        }

        $book = fn (?int $doctorId): Appointment => $this->appointments->book([
            'doctor_id' => $doctorId,
            'service_id' => $service->id,
            'starts_at' => $start,
            'patient_name' => $name,
            'patient_phone' => $phone,
            'chat_conversation_id' => $conversation->id,
            'note' => $this->detailsNote($action),
        ], BookingAudience::Patient, AppointmentSource::Assistant);

        try {
            try {
                $appointment = $book($doctor?->id);
            } catch (BookingRefused $refusal) {
                // The doctor chosen by the clinic's rule has no offered time then, but another one does.
                $free = $doctor === null && $refusal->reason === 'not_a_slot' ? $this->freeAt($shop, $service, $start) : null;

                if ($free === null) {
                    throw $refusal;
                }

                $appointment = $book($free->doctorId);
            }
        } catch (BookingRefused $refusal) {
            // Booked a moment ago by another run for this chat.
            if (($booked = $existing()) !== null) {
                return $this->done($this->confirmation('booked', $booked, $shop, $locale));
            }

            return $this->refused($refusal, $shop, $service, $doctor, $date, $time, null, $locale);
        }

        return $this->done($this->confirmation('booked', $appointment, $shop, $locale));
    }

    /**
     * The visit asked for and then the ones at another time of their own ("skin check at 11 and an ECG at 12"), each
     * checked and booked by itself. Whatever could not be booked is said, never dropped.
     *
     * @param  array<string, mixed>  $action
     * @param  callable(): Outcome  $first
     * @return Outcome
     */
    private function bookEach(array $action, ChatConversation $conversation, Shop $shop, string $locale, callable $first, ?string $date): array
    {
        $had = $this->visits($conversation)->pluck('id');
        $outcome = $first();
        $more = array_slice(array_filter(is_array($action['also_visits'] ?? null) ? $action['also_visits'] : [], is_array(...)), 0, self::MAX_EXTRA_SERVICES);

        if ($more === [] || $this->visits($conversation)->pluck('id')->diff($had)->isEmpty()) {
            return $outcome;
        }

        $failed = [];
        $handoff = $outcome['handoff'];

        foreach ($more as $visit) {
            $next = $this->carryOut([
                ...$action,
                'type' => 'book',
                'service' => $this->field($visit, 'service'),
                'doctor' => $this->field($visit, 'doctor'),
                'date' => $this->field($visit, 'date') !== '' ? $this->field($visit, 'date') : (string) $date,
                'time' => $this->field($visit, 'time'),
                'also_services' => [],
                'also_people' => [],
                'also_visits' => [],
            ], $conversation, $shop, $locale);
            $handoff ??= $next['handoff'];

            if ($next['feedback'] !== null || $next['handoff'] !== null || ! $this->claims($next['reply'])) {
                $failed[] = $this->say('other_not_booked', $locale, ['service' => $this->field($visit, 'service'), 'time' => $this->field($visit, 'time')]).' '.$next['reply'];
            }
        }

        $made = $this->visits($conversation)->reject(fn (Appointment $visit): bool => $had->contains($visit->id))->values();

        return ['reply' => trim(implode(' ', [$this->confirmations($made, $shop, $locale), ...$failed])), 'handoff' => $handoff, 'feedback' => null, 'times' => []];
    }

    /**
     * Another name or mobile number on a visit booked from this chat ("the name should be Irakli"). Every visit booked
     * under the same old name and number is corrected together.
     *
     * @param  array<string, mixed>  $action
     * @return Outcome
     */
    private function correct(?Appointment $visit, array $action, ChatConversation $conversation, Shop $shop, string $locale): array
    {
        $visits = $this->visits($conversation);
        $visit ??= $visits->map(fn (Appointment $one): string => $one->patient_name.'|'.$one->patient_phone)->unique()->count() === 1 ? $visits->first() : null;

        if ($visit === null) {
            return $this->retry('Nothing was changed: it is not clear which visit booked from this chat they mean. Ask which one; if none is listed, say the team will help with it.', $this->say('not_found', $locale));
        }

        $rawPhone = $this->field($action, 'phone');
        $phone = PhoneNormalizer::normalizeMobile($rawPhone);

        if ($rawPhone !== '' && $phone === null) {
            return $this->done($this->say('bad_phone', $locale));
        }

        $name = mb_substr(PatientName::asWritten(PatientName::clean($this->field($action, 'visit_for_name') ?: $this->field($action, 'name')), $this->latestClientText($conversation)), 0, 120);
        $changes = array_filter(['patient_name' => $name, 'patient_phone' => (string) $phone], fn (string $value): bool => $value !== '');

        if ($changes === []) {
            return $this->retry('Nothing was changed: the new name or number is not in the action. Ask for it in one short line.', $this->say('need_contact', $locale));
        }

        [$oldName, $oldPhone] = [$visit->patient_name, $visit->patient_phone];

        foreach ($visits->filter(fn (Appointment $one): bool => $one->patient_name === $oldName && $one->patient_phone === $oldPhone) as $one) {
            $this->appointments->move($one, $changes, BookingAudience::Patient);
        }

        $visit->refresh();
        $at = ClinicTime::local($shop, $visit->starts_at);

        return $this->done($this->say('corrected', $locale, [
            'service' => (string) $visit->service_name,
            'date' => $this->day($at->toDateString(), $locale),
            'time' => $at->format('H:i'),
            'name' => (string) $visit->patient_name,
            'phone' => (string) PhoneNormalizer::format($visit->patient_phone),
        ]));
    }

    /**
     * The answer to a bare "yes" or "ok" that only takes note of what was just booked, moved or cancelled: nothing is
     * left to do, so neither the model nor the team is asked. Null when the words are anything more.
     */
    public function acknowledged(ChatConversation $conversation, Shop $shop, string $locale): ?string
    {
        $words = trim((string) preg_replace('/[^\p{L}]+/u', ' ', mb_strtolower($this->latestClientText($conversation))));

        if (preg_match('/^(?:(?:კი|ჰო|ხო|დიახ|კარგი|კაი|ოკ|ოკეი|გასაგებია|სუპერ|მაწყობს|მიწყობს|ki|ho|xo|diax|diakh|kargi|kai|gasagebia|super|yes|yep|ok|okay|great|perfect|да|хорошо|ок|отлично)(?: |$))+(?:(?:გადმომიტანეთ|გადაიტანეთ|გადამიტანეთ|ჩამწერეთ|ჩამიწერეთ|დამიჯავშნეთ|gadaitanet|gadmomitanet|chamweret|chamceret|book it|move it)(?: |$))?$/u', $words) !== 1) {
            return null;
        }

        $last = (string) (collect($conversation->currentMessages())->last(fn (array $message): bool => (bool) ($message['fromShop'] ?? false))['text'] ?? '');

        if (! $this->claims($last) || str_ends_with(rtrim($last), '?')) {
            return null;
        }

        $visit = $this->visits($conversation)->first(fn (Appointment $one): bool => $one->status === AppointmentStatus::Confirmed && str_contains($last, ClinicTime::local($shop, $one->starts_at)->format('H:i')));

        if ($visit === null) {
            return $this->visits($conversation)->isEmpty() && $this->recentlyCancelled($conversation) && preg_match('/ტანეთ|წერეთ|ვშნეთ|tanet|weret|ceret|book|move/u', $words) !== 1 ? $this->say('cancelled_noted', $locale) : null;
        }

        $at = ClinicTime::local($shop, $visit->starts_at);

        return $this->say('see_you', $locale, ['date' => $this->day($at->toDateString(), $locale), 'time' => $at->format('H:i')]);
    }

    /**
     * The other people named in the action (the first one is "visit_for_name" or "name"), each with their own name.
     *
     * @param  array<string, mixed>  $action
     * @return list<array{name: string, service: string, details: string}>
     */
    private function otherPeople(array $action): array
    {
        $people = [];

        foreach (is_array($action['also_people'] ?? null) ? $action['also_people'] : [] as $person) {
            if (! is_array($person)) {
                continue;
            }

            $people[] = [
                'name' => mb_substr(PatientName::clean($this->field($person, 'visit_for_name')), 0, 120),
                'service' => $this->field($person, 'service'),
                'details' => mb_substr($this->field($person, 'details'), 0, 300),
            ];
        }

        return $people;
    }

    /**
     * Two or more people in one message: each visit is booked under its own name with the same phone, at the same time
     * when two specialists are free then and otherwise at the nearest free time after it, one right after the other. The
     * reply names every person with their time.
     *
     * @param  array<string, mixed>  $action
     * @param  list<array{name: string, service: string, details: string}>  $others
     * @param  list<Service>  $extras
     * @return Outcome
     */
    private function bookPeople(array $action, ChatConversation $conversation, Shop $shop, Service $service, ?Doctor $doctor, CarbonImmutable $start, string $firstName, string $phone, array $others, array $extras, string $locale): array
    {
        if ($extras !== []) {
            return $this->retry('Nothing was booked: several people together with several services each cannot be booked in one go. Ask them to book one person at a time, or say the team can arrange it (then hand off with "requested").', $this->say('one_by_one', $locale));
        }

        if (1 + count($others) > self::MAX_PEOPLE) {
            return $this->toTeam($this->say('team_books', $locale));
        }

        $all = Service::query()->where('is_active', true)->get()->toBase();
        $people = [['name' => $firstName, 'service' => $service, 'details' => $this->detailsNote($action)]];

        foreach ($others as $other) {
            $theirs = $other['service'] === '' ? $service : $this->named($all, $other['service']);

            if (! $theirs instanceof Service) {
                return $this->retry("Nothing was booked: no service is called \"{$other['service']}\". Tell them which of the listed services you could not match and ask which they mean.", $this->say('which_service', $locale));
            }

            if (! $this->bookableDoctors()->contains(fn (Doctor $one): bool => $one->offers($theirs))) {
                return $this->toTeam($this->say('team_books', $locale));
            }

            $people[] = ['name' => $other['name'], 'service' => $theirs, 'details' => $other['details'] === '' ? null : $other['details']];
        }

        $names = collect($people)->map(fn (array $person): string => mb_strtolower($person['name']));

        if ($names->contains('') || $names->unique()->count() !== $names->count()) {
            return $this->done($this->say('need_names', $locale));
        }

        $rules = BookingRules::for($shop);
        $fresh = collect($people)->reject(fn (array $person): bool => $this->visitOf($conversation, $person['name'], $person['service'], $start) !== null)->count();
        $have = $this->visits($conversation)->count();

        if ($have === 0 && $fresh > $rules->maxUpcoming) {
            return $this->done($this->say('group_too_big', $locale, ['count' => (string) $rules->maxUpcoming]));
        }

        if ($have + $fresh > $rules->maxUpcoming) {
            return $this->done($this->say('too_many_group', $locale, ['count' => (string) $rules->maxUpcoming, 'have' => (string) $have, 'people' => (string) $fresh]));
        }

        $made = collect();

        foreach ($people as $index => $person) {
            if (($existing = $this->visitOf($conversation, $person['name'], $person['service'], $start)) !== null) {
                $made->push($existing);

                continue;
            }

            if ($this->overlapsOwnVisit($conversation, $person['name'], $person['service'], $index === 0 ? $doctor : null, $start)) {
                return $this->done($this->say('busy', $locale));
            }

            try {
                $made->push($this->bookPerson($conversation, $shop, $person, $index === 0 ? $doctor : null, $start, $phone, first: $index === 0));
            } catch (BookingRefused $refusal) {
                if ($made->isEmpty()) {
                    return $this->refused($refusal, $shop, $person['service'], $doctor, ClinicTime::date($shop, $start), ClinicTime::local($shop, $start)->format('H:i'), null, $locale);
                }

                $say = $refusal->reason === 'too_many'
                    ? $this->say('group_limit', $locale, ['count' => (string) $rules->maxUpcoming, 'name' => $person['name']])
                    : $this->say('group_partial_day', $locale, ['name' => $person['name']]);

                return $this->done($this->groupConfirmation($made, $shop, $locale, closing: false).' '.$say);
            }
        }

        return $this->done($this->groupConfirmation($made, $shop, $locale));
    }

    /**
     * One person's visit: at the time asked for when a specialist is free then, else the nearest free time of that day
     * (after it first). The first person's refusal is thrown, so the patient is offered other times.
     *
     * @param  array{name: string, service: Service, details: string|null}  $person
     *
     * @throws BookingRefused
     */
    private function bookPerson(ChatConversation $conversation, Shop $shop, array $person, ?Doctor $doctor, CarbonImmutable $start, string $phone, bool $first): Appointment
    {
        $book = fn (?int $doctorId, CarbonImmutable $at): Appointment => $this->appointments->book([
            'doctor_id' => $doctorId,
            'service_id' => $person['service']->id,
            'starts_at' => $at,
            'patient_name' => $person['name'],
            'patient_phone' => $phone,
            'chat_conversation_id' => $conversation->id,
            'note' => $person['details'],
            'companion' => true,
        ], BookingAudience::Patient, AppointmentSource::Assistant);

        $date = ClinicTime::date($shop, $start);

        try {
            try {
                return $book($doctor?->id, $start);
            } catch (BookingRefused $refusal) {
                $free = $doctor === null && $refusal->reason === 'not_a_slot' ? $this->freeAt($shop, $person['service'], $start) : null;

                if ($free === null) {
                    throw $refusal;
                }

                return $book($free->doctorId, $start);
            }
        } catch (BookingRefused $refusal) {
            if ($first || in_array($refusal->reason, ['too_many', 'booking_off', 'too_late'], true)) {
                throw $refusal;
            }
        }

        $schedule = ClinicSchedule::load($shop, $date, $date);
        $nearest = $this->daySlots($schedule, $person['service'], null, $date)
            ->sortBy(fn (Slot $slot): array => [$slot->start->lt($start) ? 1 : 0, abs($slot->start->getTimestamp() - $start->getTimestamp()), $slot->doctorId])
            ->first();

        if (! $nearest instanceof Slot) {
            throw new BookingRefused('not_a_slot');
        }

        return $book($nearest->doctorId, $nearest->start);
    }

    /**
     * The visit this chat already holds for that person and service on the day asked for (a retried job).
     */
    private function visitOf(ChatConversation $conversation, string $name, Service $service, CarbonImmutable $start): ?Appointment
    {
        return $this->visits($conversation)->first(fn (Appointment $visit): bool => $visit->service_id === $service->id
            && mb_strtolower(trim((string) $visit->patient_name)) === mb_strtolower($name)
            && $visit->starts_at->toDateString() === $start->toDateString());
    }

    /**
     * Every person booked with their time, the address and the way to cancel said once.
     *
     * @param  Collection<int, Appointment>  $visits
     */
    private function groupConfirmation(Collection $visits, Shop $shop, string $locale, bool $closing = true): string
    {
        $visits = $visits->values();
        $lines = $visits->map(function (Appointment $visit) use ($shop, $locale): string {
            $at = ClinicTime::local($shop, $visit->starts_at);

            return $this->say($visit->status === AppointmentStatus::Pending ? 'pending_for' : 'booked_for', $locale, [
                'name' => (string) $visit->patient_name,
                'service' => (string) $visit->service_name,
                'doctor' => (string) Doctor::query()->find($visit->doctor_id)?->name,
                'date' => $this->day($at->toDateString(), $locale),
                'time' => $at->format('H:i'),
            ]);
        })->implode(' ');

        if ($visits->map(fn (Appointment $visit): int => $visit->starts_at->getTimestamp())->unique()->count() > 1) {
            $lines .= ' '.$this->say('group_apart', $locale);
        }

        if (! $closing) {
            return $lines;
        }

        return $lines.(filled($shop->address) ? ' '.$this->say('address', $locale, ['address' => rtrim($shop->address, '.')]) : '').' '.$this->cancelHint($visits->first(), $shop, $locale);
    }

    /**
     * Whether this chat already holds a visit for the same person that overlaps the time asked for.
     */
    private function overlapsOwnVisit(ChatConversation $conversation, string $name, Service $service, ?Doctor $doctor, CarbonImmutable $start): bool
    {
        $minutes = $doctor?->durationFor($service) ?? $service->duration_minutes;
        $end = $start->addMinutes($minutes);

        return $this->visits($conversation)->contains(fn (Appointment $visit): bool => mb_strtolower(trim((string) $visit->patient_name)) === mb_strtolower($name)
            && $visit->starts_at->lt($end) && $visit->ends_at->gt($start));
    }

    /**
     * What the client said about the car or the pet (make and plate, breed and weight), kept on the visit for the specialist.
     *
     * @param  array<string, mixed>  $action
     */
    private function detailsNote(array $action): ?string
    {
        $details = mb_substr($this->field($action, 'details'), 0, 300);

        return $details === '' ? null : $details;
    }

    /**
     * The group made of exactly these services that someone (or the asked-for doctor) can do, if there is one.
     *
     * @param  list<Service>  $services
     */
    private function groupOf(array $services, ?Doctor $doctor): ?Service
    {
        $wanted = collect($services)->map(fn (Service $service): int => $service->id)->unique()->sort()->values()->all();

        return Service::query()->with('items')->where('is_active', true)->whereHas('items')->orderBy('id')->get()->first(
            fn (Service $group): bool => $group->items->pluck('id')->sort()->values()->all() === $wanted
                && ($doctor !== null ? $doctor->offers($group) : $this->bookableDoctors()->contains(fn (Doctor $one): bool => $one->offers($group))),
        );
    }

    /**
     * Several services in one go: one specialist does them one after another, each its own visit, starting where the
     * time offered starts. A specialist is only used when every one of them fits before closing.
     *
     * @param  list<Service>  $services
     * @return Outcome
     */
    private function bookTogether(ChatConversation $conversation, Shop $shop, array $services, ?Doctor $doctor, CarbonImmutable $start, string $name, string $phone, string $locale): array
    {
        $rest = array_slice($services, 1);
        $date = ClinicTime::date($shop, $start);
        $time = ClinicTime::local($shop, $start)->format('H:i');
        $free = $this->freeAt($shop, $services[0], $start, $doctor?->id, null, $rest);

        if ($free === null) {
            return $this->refused(new BookingRefused('not_a_slot'), $shop, $services[0], $doctor, $date, $time, null, $locale, $rest);
        }

        $buffer = Doctor::query()->find($free->doctorId)?->buffer_minutes ?? BookingRules::for($shop)->buffer;
        $made = [];
        $cursor = $start;

        foreach ($services as $one) {
            try {
                $visit = $this->appointments->book([
                    'doctor_id' => $free->doctorId,
                    'service_id' => $one->id,
                    'starts_at' => $cursor,
                    'patient_name' => $name,
                    'patient_phone' => $phone,
                    'chat_conversation_id' => $conversation->id,
                ], BookingAudience::Patient, AppointmentSource::Assistant);
            } catch (BookingRefused) {
                if ($made === []) {
                    return $this->refused(new BookingRefused('not_a_slot'), $shop, $services[0], $doctor, $date, $time, null, $locale, $rest);
                }

                // The first ones are booked and said so; the rest goes to the team rather than being dropped in silence.
                return ['reply' => $this->confirmations(collect($made), $shop, $locale).' '.$this->say('partial', $locale, ['service' => $one->name]), 'handoff' => HandoffReason::Requested, 'feedback' => null, 'times' => [], 'told' => true];
            }

            $made[] = $visit;
            $cursor = CarbonImmutable::instance($visit->ends_at)->addMinutes($buffer);
        }

        return $this->done($this->confirmations(collect($made), $shop, $locale));
    }

    /**
     * The visit and the ones booked right after it in the same chat (the rest of one multi-service booking).
     *
     * @return Collection<int, Appointment>
     */
    private function chain(ChatConversation $conversation, Appointment $first, int $more): Collection
    {
        return $this->visits($conversation)
            ->filter(fn (Appointment $visit): bool => $visit->doctor_id === $first->doctor_id && $visit->starts_at->gte($first->starts_at))
            ->values()->take($more + 1);
    }

    /**
     * Whether this one message asks to be booked: it brings the number together with the time (nobody gives their
     * number just to ask whether a time is free). The time itself must still be the patient's own words, see chosen().
     *
     * @param  array<string, mixed>  $action
     */
    private function bookingAsked(array $action, ChatConversation $conversation): bool
    {
        $digits = preg_replace('/\D/', '', $this->field($action, 'phone')) ?? '';

        if ($this->field($action, 'name') === '' || strlen($digits) < 9) {
            return false;
        }

        $latest = [];

        foreach (array_reverse($conversation->currentMessages()) as $message) {
            if ($message['fromShop'] ?? false) {
                break;
            }

            $latest[] = (string) ($message['text'] ?? '');
        }

        return str_contains((string) preg_replace('/\D/', '', implode(' ', $latest)), substr($digits, -9));
    }

    /**
     * The one doctor the patient asked for by specialty ("к дерматологу", "dermatologist", "დერმატოლოგთან"), when the model
     * left "doctor" empty: the only bookable doctor of that specialty who does the service. Null when no specialty is named,
     * none or several doctors fit (then the clinic's own rule picks).
     */
    private function doctorOfAskedSpecialty(ChatConversation $conversation, Service $service): ?Doctor
    {
        $text = mb_strtolower(collect($conversation->currentMessages())->reject(fn (array $message): bool => (bool) ($message['fromShop'] ?? false))->pluck('text')->implode("\n"));

        foreach (self::SPECIALTY_WORDS as $stems) {
            $pattern = '/(?<!\p{L})(?:'.$stems.')/u';

            if (preg_match($pattern, $text) !== 1) {
                continue;
            }

            $fitting = $this->bookableDoctors()->filter(fn (Doctor $doctor): bool => $doctor->offers($service) && preg_match($pattern, mb_strtolower((string) $doctor->specialty)) === 1)->values();

            return $fitting->count() === 1 ? $fitting->first() : null;
        }

        return null;
    }

    /**
     * The action with the name and mobile number the patient wrote in this message, when the model left them out: the number
     * is any mobile number in the words, the name a segment (between commas or lines) of two or three words with no digits
     * (Latin ones capitalised) that is not a service's name. Nothing is guessed when that is not exactly one segment.
     *
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function withContactFromMessage(array $action, ChatConversation $conversation): array
    {
        $text = $this->latestClientText($conversation);

        if (PhoneNormalizer::normalizeMobile($this->field($action, 'phone')) === null) {
            preg_match_all('/\+?\d[\d \-()]{7,}\d/u', $text, $numbers);

            foreach ($numbers[0] as $number) {
                if (PhoneNormalizer::normalizeMobile($number) !== null) {
                    $action['phone'] = $number;

                    break;
                }
            }
        }

        if ($this->field($action, 'name') === '' && $this->field($action, 'visit_for_name') !== '') {
            $action['name'] = $this->field($action, 'visit_for_name');
        }

        if ($this->field($action, 'name') !== '' || $this->field($action, 'phone') === '') {
            return $action;
        }

        if (($beside = $this->nameBesideNumber($text)) !== '') {
            $action['name'] = $beside;

            return $action;
        }

        $services = Service::query()->where('is_active', true)->pluck('name')->map(fn (mixed $name): string => mb_strtolower((string) $name))->all();
        $names = [];

        foreach (preg_split('/[,;\n]+/u', $text) ?: [] as $segment) {
            $segment = trim((string) preg_replace('/^(?:(?:chemi\s+)?(?:saxeli|sakheli|name)|my\s+name\s+is|ჩემი\s+სახელია|სახელი)\s*[:\-]?\s+/iu', '', trim((string) preg_replace('/\s+/u', ' ', $segment))));
            $words = $segment === '' ? [] : explode(' ', $segment);

            $isName = count($words) >= 2 && count($words) <= 3 && collect($words)->every(fn (string $word): bool => preg_match('/^[\p{L}.\x{2019}\'-]+$/u', $word) === 1
                && preg_match('/^[a-z]/', $word) !== 1);

            if (! $isName || collect($services)->contains(fn (string $service): bool => $service !== '' && (str_contains(mb_strtolower($segment), $service) || str_contains($service, mb_strtolower($segment))))) {
                continue;
            }

            $names[] = $segment;
        }

        if (count($names) === 1) {
            $action['name'] = $names[0];
        }

        return $action;
    }

    /**
     * The action with the name and number they gave anywhere in this chat, when the model left one out: the latest mobile
     * number, and a name written beside a number or as the whole answer to the question for it.
     *
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function withContactFromChat(array $action, ChatConversation $conversation): array
    {
        $messages = $conversation->currentMessages();
        $name = $this->field($action, 'name') !== '' ? $this->field($action, 'name') : $this->field($action, 'visit_for_name');
        $phone = $this->field($action, 'phone');

        foreach (array_reverse(array_keys($messages)) as $index) {
            if ($messages[$index]['fromShop'] ?? false) {
                continue;
            }

            $text = (string) ($messages[$index]['text'] ?? '');

            if ($phone === '' && preg_match_all('/\+?\d[\d \-()]{7,}\d/u', $text, $numbers) > 0) {
                $phone = collect($numbers[0])->first(fn (string $number): bool => PhoneNormalizer::normalizeMobile($number) !== null) ?? '';
            }

            if ($name === '') {
                $asked = $index > 0 && ($messages[$index - 1]['fromShop'] ?? false) && preg_match('/სახელ|\bname\b|имя/iu', (string) ($messages[$index - 1]['text'] ?? '')) === 1;
                $name = $this->nameBesideNumber($text) ?: ($asked ? $this->nameIn($text) : '');
            }
        }

        // Someone with a visit from this chat already gave both.
        $visit = $this->visits($conversation)->last();
        $name = $name !== '' ? $name : (string) $visit?->patient_name;
        $phone = $phone !== '' ? $phone : (string) $visit?->patient_phone;

        return [...$action, 'name' => $name, 'phone' => $phone];
    }

    /**
     * The name written right beside a mobile number ("oto 599123456", "ზურა, 599123456"), or "" when there is none.
     */
    private function nameBesideNumber(string $text): string
    {
        $segments = array_values(array_filter(array_map(trim(...), preg_split('/[,;\n]+/u', $text) ?: []), fn (string $segment): bool => $segment !== ''));

        foreach ($segments as $index => $segment) {
            if (preg_match('/\+?\d[\d \-()]{7,}\d/u', $segment, $number) !== 1 || PhoneNormalizer::normalizeMobile($number[0]) === null) {
                continue;
            }

            $rest = str_replace($number[0], ' ', $segment);
            $rest = trim((string) preg_replace('/(?<!\p{L})(?:ჩემი|ტელ(?:ეფონი)?|ნომერი|მობილური|chemi|tel(?:efoni)?|nomeri|mobiluri|phone|number|mobile|mob|my|is|тел(?:ефон)?|номер)(?!\p{L})|[:.()\-]/iu', ' ', $rest));

            return $rest !== '' ? $this->nameIn($rest) : ($index > 0 ? $this->nameIn($segments[$index - 1]) : '');
        }

        return '';
    }

    /**
     * These words when they can only be a name: one to three words of letters, none of them a word of a service, a day, an
     * answer or a request. Latin letters are capitalised.
     */
    private function nameIn(string $text): string
    {
        $text = PatientName::clean($text);
        $words = array_values(array_filter(explode(' ', $text), fn (string $word): bool => $word !== ''));

        if ($words === [] || count($words) > 3 || collect($words)->contains(fn (string $word): bool => preg_match("/^[\p{L}.\x{2019}'-]{2,}$/u", $word) !== 1)) {
            return '';
        }

        if (SpokenDay::mentioned($text, now()->toDateString()) || SpokenTime::namesCalendarDay($text)
            || preg_match('/(?<!\p{L})(?:კი|არა|დიახ|ჰო|ხო|კარგი|კაი|გამარჯობა|მადლობა|პირველი|მეორე|მესამე|ბოლო|ნებისმიერი|მინდა|დამირეკ|ჩამწერ|გთხოვ|საღამო|დილა|დილით|ki|ara|diax|ho|xo|kargi|kai|gamarjoba|madloba|pirveli|meore|bolo|minda|damirek|chamwer|gtxov|dilit|saghamo|yes|no|ok|okay|hi|hello|thanks|please|first|second|last|call|book|да|нет|привет|спасибо|хорошо)/iu', $text) === 1) {
            return '';
        }

        // Questions, "wait", "I will write later" and other verbs: no name, however short the answer is.
        if (preg_match('/(?<!\p{L})(?:რა|რატომ|როდის|როგორ|რამდენ\p{L}*|სად|ვინ|ვისი|ერთი|იქნებ|შეიძლება|აუ|უი|ra|ratom|rodis|rogor|ramden\p{L}*|sad|vin|erti|what|why|when|where|how|who|which|wait|later|one|minute|moment|nothing|что|как|где|когда|почему|сколько|подожд\p{L}*|минут\p{L}*)(?!\p{L})'
            .'|ფიქრ|მოიც|აცად|ლოდ|წუთ|წამი|მოგვიან|მოგწერ|დაგირეკ|გადავი|pikr|fikr|moica|moitsa|wut|mogwer'
            .'|(?<!ელისაბ)(?:ეთ|ართ|ერთ|ვართ|ებ|ავთ)(?!\p{L})/iu', $text) === 1) {
            return '';
        }

        $services = Service::query()->where('is_active', true)->pluck('name')->flatMap(fn (mixed $name): array => preg_split('/[^\p{L}]+/u', mb_strtolower((string) $name)) ?: [])->filter(fn (string $word): bool => mb_strlen($word) >= 4);

        if (collect($words)->contains(fn (string $word): bool => $services->contains(fn (string $service): bool => mb_substr($service, 0, 4) === mb_substr(mb_strtolower($word), 0, 4)))) {
            return '';
        }

        return implode(' ', array_map(fn (string $word): string => preg_match('/^[a-z]/', $word) === 1 ? ucfirst($word) : $word, $words));
    }

    /**
     * Every doctor who takes bookings and does all of these services (the one asked for, when there is one).
     *
     * @param  list<Service>  $services
     * @return Collection<int, Doctor>
     */
    private function doctorsFor(array $services, ?Doctor $only = null): Collection
    {
        return $this->bookableDoctors()->filter(fn (Doctor $doctor): bool => ($only === null || $doctor->id === $only->id)
            && collect($services)->every(fn (Service $one): bool => $doctor->offers($one)))->values();
    }

    /**
     * @return Outcome
     */
    private function move(Appointment $visit, ChatConversation $conversation, Shop $shop, Service $service, ?Doctor $doctor, ?string $date, ?string $time, string $locale): array
    {
        if ($date === null || $time === null) {
            return $this->offer($shop, $service, $doctor, $date, $time, $visit, $locale);
        }

        [$doctor, $refusal] = $this->chosen($conversation, $shop, $service, $doctor, $date, $time, $visit, $locale);

        if ($refusal !== null) {
            return $refusal;
        }

        $start = ClinicTime::at($shop, $date, $time);

        if ($visit->starts_at->lt(now()->addHours(BookingRules::for($shop)->cancelNoticeHours))) {
            return $this->tooLate($shop, $locale);
        }

        if ($visit->starts_at->equalTo($start) && ($doctor === null || $doctor->id === $visit->doctor_id)) {
            return $this->done($this->confirmation('moved', $visit, $shop, $locale));
        }

        // Only offered times (its own old time does not stand in the way): the same doctor's first.
        $free = $this->freeAt($shop, $service, $start, $doctor?->id ?? $visit->doctor_id, $visit->id)
            ?? ($doctor === null ? $this->freeAt($shop, $service, $start, null, $visit->id) : null);

        if ($free === null) {
            $why = $date > ClinicTime::addDays(ClinicTime::today($shop), BookingRules::for($shop)->daysAhead) ? 'too_far' : 'not_a_slot';

            return $this->refused(new BookingRefused($why), $shop, $service, $doctor, $date, $time, $visit, $locale);
        }

        try {
            $moved = $this->appointments->move($visit, ['starts_at' => $start, 'doctor_id' => $free->doctorId], BookingAudience::Patient);
        } catch (BookingRefused $refusal) {
            return $this->refused($refusal, $shop, $service, $doctor, $date, $time, $visit, $locale);
        }

        // The offer is used up: a later "yes" or time is about something new.
        Cache::forget($this->offerKey($conversation));

        return $this->done($this->confirmation('moved', $moved, $shop, $locale));
    }

    /**
     * Whether the action is for another person or another service than the visit being talked about: that visit stays as it is.
     *
     * @param  array<string, mixed>  $action
     */
    private function isForSomethingElse(array $action, ?Appointment $visit, string $latest): bool
    {
        if ($visit === null || $this->field($action, 'type') === 'move') {
            return false;
        }

        $for = $this->field($action, 'visit_for_name');
        $service = $this->field($action, 'service');

        return $this->otherPeople($action) !== []
            || ($for !== '' && mb_strtolower(PatientName::clean($for)) !== mb_strtolower((string) $visit->patient_name))
            || ($service !== '' && $this->named(Service::query()->where('is_active', true)->get()->toBase(), $service)?->id !== $visit->service_id && $this->saysWordOf($service, $latest));
    }

    /**
     * The several times the business just asked about, when the whole answer is a yes (perhaps with the name and number)
     * that chooses none of them. [] otherwise.
     *
     * @return list<Option>
     */
    private function unanswered(ChatConversation $conversation, string $latest, Shop $shop): array
    {
        $asked = $this->lastShopText($conversation);

        if (str_contains($latest, '?') || preg_match(self::YES, mb_strtolower($latest)) !== 1 || SpokenTime::refuses($latest) || preg_match(self::NOT_YET, $latest) === 1
            || SpokenTime::clockTime($latest) !== null || SpokenDay::mentioned($latest, ClinicTime::today($shop)) || SpokenTime::namesCalendarDay($latest)
            || ! str_contains($asked, '?') || preg_match('/\d{1,2}:\d{2}/', $asked) !== 1) {
            return [];
        }

        $told = $this->toldOptions($conversation, Cache::get($this->offerKey($conversation)));

        return count($told) >= 2 && count($told) <= 5 && $this->agreedOffer($conversation, $latest, $shop) === [] ? $told : [];
    }

    private function lastShopText(ChatConversation $conversation): string
    {
        return (string) (collect($conversation->currentMessages())->last(fn (array $message): bool => (bool) ($message['fromShop'] ?? false))['text'] ?? '');
    }

    /**
     * The visit the client is moving although the action does not say which: the one the last free times were offered for,
     * or their only visit when they or the business's last question speak of moving. Null when they ask for one more visit.
     */
    private function movingVisit(ChatConversation $conversation, string $latest): ?Appointment
    {
        $visits = $this->visits($conversation);

        if ($visits->isEmpty() || SpokenTime::asksForOneMore($latest)) {
            return null;
        }

        $record = Cache::get($this->offerKey($conversation));
        $offered = is_array($record) && isset($record['visit']) ? $visits->first(fn (Appointment $visit): bool => $visit->id === $record['visit']) : null;

        if ($offered !== null || $visits->count() > 1) {
            return $offered;
        }

        $asked = (string) (collect($conversation->currentMessages())->last(fn (array $message): bool => (bool) ($message['fromShop'] ?? false))['text'] ?? '');
        $spoken = preg_match(self::MOVING, $latest) === 1 || (str_contains($asked, '?') && preg_match(self::MOVING, $asked) === 1);

        return $spoken ? $visits->first() : null;
    }

    /**
     * What to do when the client's whole message is a yes to the one time that was offered, but the model filled no action:
     * the move, or the booking when their name and number are known. Null when nothing was agreed.
     *
     * @return array<string, mixed>|null
     */
    public function agreedAction(ChatConversation $conversation, Shop $shop): ?array
    {
        $latest = $this->latestClientText($conversation);
        $agreed = str_contains($latest, '?') || mb_strlen($latest) > 40 || preg_match(self::YES, mb_strtolower($latest)) !== 1 ? [] : $this->agreedOffer($conversation, $latest, $shop);

        $asked = $this->lastShopText($conversation);

        // The yes must answer the question about that very time, not another question asked since.
        if (count($agreed) !== 1 || ! str_contains($asked, '?') || preg_match('/(?<!\d)0?'.preg_quote(ltrim($agreed[0]['time'], '0'), '/').'(?!\d)/', $asked) !== 1) {
            return null;
        }

        $moving = $this->movingVisit($conversation, $latest);
        $record = Cache::get($this->offerKey($conversation));

        if ($moving !== null) {
            return ['type' => 'move', 'visit' => 0, 'date' => $agreed[0]['date'], 'time' => $agreed[0]['time']];
        }

        $contact = $this->withContactFromChat([], $conversation);

        return isset($record['service']) && $contact['name'] !== '' && $contact['phone'] !== ''
            ? ['type' => 'book', 'service' => '', 'date' => $agreed[0]['date'], 'time' => $agreed[0]['time'], ...$contact]
            : null;
    }

    /**
     * @return Outcome
     */
    private function cancel(?Appointment $visit, ?string $date, ?string $time, Shop $shop, string $locale): array
    {
        $at = $visit !== null ? ClinicTime::local($shop, $visit->starts_at) : null;

        // The day and time must agree with the number, so a list that changed meanwhile never loses the wrong visit.
        if ($visit === null || ($date !== null && $date !== $at->toDateString()) || ($time !== null && $time !== $at->format('H:i'))) {
            return $this->retry('Nothing was cancelled: that is not one of the visits booked from this chat. If they mean a visit that is not listed, say the team will help with it; otherwise ask which listed visit they mean.', $this->say('not_found', $locale));
        }

        try {
            $this->appointments->cancel($visit, BookingAudience::Patient, reason: 'Cancelled by the patient in the chat');
        } catch (BookingRefused) {
            return $this->tooLate($shop, $locale);
        }

        return $this->done($this->confirmation('cancelled', $visit, $shop, $locale));
    }

    /**
     * The day to look at or to book. The client's own words decide it (SpokenDay); the model's reading counts only where
     * they leave a choice, or name no day at all.
     */
    private function wantedDate(string $type, ?string $read, ChatConversation $conversation, string $latest, Shop $shop): ?string
    {
        $this->loosely = $this->elsewhen = false;
        $this->fitting = null;

        // Cancelling checks the day against the visit they have; the words may name other days too.
        if (! in_array($type, ['book', 'find_times', 'move'], true)) {
            return $this->resolvedDate($read, $latest, $shop);
        }

        $today = ClinicTime::today($shop);
        $words = $latest;
        $record = Cache::get($this->offerKey($conversation));

        // "Tomorrow?" "For which service?" "A consultation": the day they named before still holds.
        if (! is_array($record) && $type !== 'move' && ! SpokenDay::mentioned($latest, $today) && ! SpokenDay::mentioned($this->lastShopText($conversation), $today)) {
            $words = collect($conversation->currentMessages())->reject(fn (array $message): bool => (bool) ($message['fromShop'] ?? false))
                ->map(fn (array $message): string => (string) ($message['text'] ?? ''))
                ->last(fn (string $text): bool => SpokenDay::mentioned($text, $today)) ?? $latest;
        }

        $offered = is_array($record) ? array_column($record['options'] ?? [], 'date') : [];

        if (! SpokenDay::mentioned($words, $today)) {
            // "Another day?" after times were offered: the days after those, not today and not the same day again.
            if ($offered !== [] && SpokenDay::asksForAnother($latest)) {
                $this->loosely = $this->elsewhen = true;

                return ClinicTime::addDays(max(array_column($this->toldOptions($conversation, $record), 'date')), 1);
            }

            return $this->resolvedDate($read, $latest, $shop);
        }

        [$date, $this->loosely] = SpokenDay::settle($words, $read, $today, $offered);

        if ($this->loosely) {
            $said = SpokenDay::read($words, $today);
            $this->fitting = match (true) {
                $said['dates'] !== [] => $said['dates'],
                $said['from'] !== null || $said['to'] !== null => ClinicTime::dates($said['from'] ?? $today, $said['to'] ?? ClinicTime::addDays($said['from'], self::CALENDAR_DAYS - 1)),
                default => null,
            };
        }

        return $date;
    }

    /**
     * The date as the client means it: "tomorrow" is always tomorrow (the model sometimes answers with today), "ზეგ" is the
     * day after it (the model often answers with tomorrow), and a past
     * day and month (15 March in December) is the next time it comes round.
     */
    private function resolvedDate(?string $date, string $text, Shop $shop): ?string
    {
        $today = ClinicTime::today($shop);
        $text = mb_strtolower($text);
        $ahead = SpokenTime::daysAhead($text);

        // "ზეგ" comes back from the model as tomorrow, "xval xutis naxevarze" as Thursday: the only word for the day decides.
        if ($ahead !== null && $ahead >= 1 && ! SpokenTime::namesCalendarDay($text)) {
            return ClinicTime::addDays($today, $ahead);
        }

        $tomorrow = preg_match('/\b(?:tomorrow|tmrw)\b|ხვალ|(?<![a-z])(?:x|kh)val|завтра/u', $text) === 1
            && preg_match('/ზეგ|(?<![a-z])zeg|day after|послезавтра|today|დღეს|dges|сегодня/u', $text) !== 1;

        if ($tomorrow && ($date === null || $date === $today)) {
            return ClinicTime::addDays($today, 1);
        }

        while ($date !== null && $date < $today && $date >= ClinicTime::addDays($today, -366)) {
            $date = CarbonImmutable::parse($date, 'UTC')->addYear()->toDateString();
        }

        return $date;
    }

    /**
     * The offered times a bare agreement or a pointer ("yes", "the first one", "the earliest", "the 11:30 one", "the later
     * one", "the second", "the last one") points at in the times last offered in this chat: one entry when it is clear,
     * several when it still fits more than one, none when the words point at nothing.
     *
     * @return list<array{date: string, time: string, doctor: int|null, name: string}>
     */
    private function agreedOffer(ChatConversation $conversation, string $text, Shop $shop): array
    {
        $record = Cache::get($this->offerKey($conversation));
        $options = $this->toldOptions($conversation, $record);

        if ($options === []) {
            return $this->agreedQuestion($conversation, $text, $shop);
        }

        $text = mb_strtolower($text);

        $declined = SpokenTime::refuses($text) || preg_match(self::NOT_YET, $text) === 1;

        // The one time that was offered, answered with the name and number it was asked with.
        if (! $declined && count($options) === 1 && ! str_contains($text, '?') && SpokenTime::clockTime($text) === null && ! SpokenDay::mentioned($text, ClinicTime::today($shop)) && ! SpokenTime::namesCalendarDay($text)
            && $this->nameBesideNumber($text) !== '') {
            return [$options[0]];
        }

        $first = preg_match('/პირველ|ადრეულ|უადრეს|pirvel|first|earliest|soonest|перв|ранн|ближайш/u', $text) === 1;
        $yes = ! $declined && preg_match(self::YES, $text) === 1;

        if ($first && preg_match('/(?<![\p{L}])(?:later|latest|last|ბოლო|გვიან|позже|последн)/u', $text) !== 1) {
            return [$options[0]];
        }

        if ($yes && count($options) === 1) {
            return [$options[0]];
        }

        $service = is_array($record) && isset($record['service']) ? Service::query()->find($record['service'])?->name : null;

        return $this->choices->pointed($text, $options, $service, ClinicTime::today($shop));
    }

    /**
     * The day and time in a question the business just asked in its own words ("Shall we move it to Thursday, 11 February at
     * 12:00?"), when the answer to it is a yes. [] when it named none, or several.
     *
     * @return list<Option>
     */
    private function agreedQuestion(ChatConversation $conversation, string $text, Shop $shop): array
    {
        $last = (string) (collect($conversation->currentMessages())->last(fn (array $message): bool => (bool) ($message['fromShop'] ?? false))['text'] ?? '');

        if (str_contains($text, '?') || preg_match(self::YES, mb_strtolower($text)) !== 1 || SpokenTime::refuses($text) || preg_match(self::NOT_YET, $text) === 1 || ! str_contains($last, '?') || $this->claims($last)
            || preg_match_all('/(?<!\d)([01]?\d|2[0-3]):([0-5]\d)(?!\d)/', $last, $times, PREG_SET_ORDER) !== 1) {
            return [];
        }

        $today = ClinicTime::today($shop);
        $days = array_values(array_filter(ClinicTime::dates($today, ClinicTime::addDays($today, BookingRules::for($shop)->daysAhead)),
            fn (string $date): bool => $this->namesDate($last, $date)));

        return count($days) === 1 ? [['date' => $days[0], 'time' => sprintf('%02d:%s', $times[0][1], $times[0][2]), 'doctor' => 0, 'name' => '']] : [];
    }

    /**
     * Whether a message of the business names this date, by its day and month however the rest is written: "პარასკევს, 25
     * დეკემბერს" and "Friday 25 December" name the same day as the app's own wording.
     */
    private function namesDate(string $message, string $date): bool
    {
        $message = (string) preg_replace('/[\s,]+/u', ' ', $message);

        return collect(['ka', 'en', 'ru'])->contains(function (string $locale) use ($message, $date): bool {
            $dayAndMonth = preg_replace('/^\D+/u', '', $this->day($date, $locale));

            return $dayAndMonth !== '' && preg_match('/(?<!\d)'.preg_quote((string) $dayAndMonth, '/').'(?!\d)/iu', $message) === 1;
        });
    }

    /**
     * The options on the days the latest of these messages of the business names ("Wednesday, 10 February"): the same hour
     * is often free on several days, and the client answered the one they read. All of them when none names their days.
     *
     * @param  list<string>  $messages  Newest first
     * @param  list<Option>  $options
     * @return list<Option>
     */
    private function onToldDays(array $messages, array $options): array
    {
        foreach ($messages as $message) {
            $named = array_values(array_filter($options, fn (array $option): bool => $this->namesDate($message, $option['date'])));

            if ($named !== []) {
                return $named;
            }
        }

        return $options;
    }

    /**
     * The offered times of this chat that the patient was actually told (not everything the app had found), in order.
     *
     * @return list<array{date: string, time: string, doctor: int|null, name: string}>
     */
    private function toldOptions(ChatConversation $conversation, mixed $record): array
    {
        $options = is_array($record) && is_array($record['options'] ?? null) ? array_values($record['options']) : [];

        foreach (array_reverse($conversation->currentMessages(), true) as $index => $message) {
            if (($message['fromShop'] ?? false) && preg_match_all('/(?<!\d)([01]?\d|2[0-3]):([0-5]\d)(?!\d)/', (string) ($message['text'] ?? ''), $found, PREG_SET_ORDER) > 0) {
                $told = array_map(fn (array $match): string => sprintf('%02d:%s', $match[1], $match[2]), $found);
                $narrowed = $this->onToldDays($this->shopTextsUpTo($conversation, $index), array_values(array_filter($options, fn (array $option): bool => in_array($option['time'], $told, true))));

                return $narrowed === [] ? $options : $narrowed;
            }
        }

        return $options;
    }

    /**
     * The business's last few messages up to this one, newest first: "Fine, 17:00 then" names no day, the offer before it did.
     *
     * @return list<string>
     */
    private function shopTextsUpTo(ChatConversation $conversation, int $index): array
    {
        $texts = array_filter(array_slice($conversation->currentMessages(), 0, $index + 1), fn (array $message): bool => (bool) ($message['fromShop'] ?? false));

        return array_slice(array_reverse(array_map(fn (array $message): string => (string) ($message['text'] ?? ''), array_values($texts))), 0, 3);
    }

    /**
     * Asks which of several offered times the patient means, with the short list.
     *
     * @param  list<array{date: string, time: string, doctor: int|null, name: string}>  $options
     * @return Outcome
     */
    private function askWhich(array $options, string $locale): array
    {
        $times = collect($options)->map(fn (array $option): string => "{$this->day($option['date'], $locale)}, {$option['time']} ({$option['name']})")->implode('; ');

        return $this->done($this->say('free', $locale, ['times' => $times]));
    }

    /**
     * A reply that corrects itself ("wait, tomorrow is Wednesday") loses the correcting part.
     */
    public static function withoutSelfCorrection(string $reply): string
    {
        $clean = preg_replace('/(?:^|(?<=[.!?]\s))[^.!?]*\b(?:wait|oops|my mistake|correction|sorry,? (?:tomorrow|today) is|actually,? (?:tomorrow|today) is)\b[^.!?]*[.!?]\s*/iu', '', $reply);

        return $clean === null || trim($clean) === '' ? $reply : trim($clean);
    }

    /**
     * Whether this chat cancelled a visit within the last day (a "yes, it is cancelled" is then true).
     */
    public function recentlyCancelled(ChatConversation $conversation): bool
    {
        return Appointment::query()->where('chat_conversation_id', $conversation->id)->where('status', AppointmentStatus::Cancelled)->where('updated_at', '>', now()->subDay())->exists();
    }

    private function offerKey(ChatConversation $conversation): string
    {
        return 'clinic-offer:'.$conversation->id;
    }

    /**
     * Whether the patient's own words chose this exact visit, and with which doctor it goes ahead. When they did not (a
     * "yes" or a bare name and number after several offered times), or the service is not the one the times were for,
     * nothing is booked: Claude is told and the free times are offered again.
     *
     * @param  list<Service>  $extras
     * @return array{0: Doctor|null, 1: Outcome|null}
     */
    private function chosen(ChatConversation $conversation, Shop $shop, Service $service, ?Doctor $doctor, string $date, string $time, ?Appointment $visit, string $locale, array $extras = []): array
    {
        $record = Cache::get($this->offerKey($conversation));
        $record = is_array($record) ? $record : null;

        if ($record !== null && ($record['service'] ?? null) !== $service->id) {
            $offered = Service::query()->find($record['service'])?->name;
            $latest = $this->latestClientText($conversation);

            // They have just named the other service themselves, with its time: the earlier offer is over.
            if ($this->saysWordOf($service->name, $latest) && ! $this->saysWordOf((string) $offered, $latest) && $this->choices->names($latest, $date, $time, ClinicTime::today($shop))) {
                return [$doctor, null];
            }

            return [$doctor, $this->retry("Nothing was booked or changed: the free times in this chat were for \"{$offered}\", but this action says \"{$service->name}\". Keep the service the patient asked for. If they really want another service, look up its times first (find_times); otherwise use \"{$offered}\".", $this->say('which_service', $locale))];
        }

        $latest = $this->latestClientText($conversation);

        // Their latest words name the day and the time themselves: whatever was offered or said before is over.
        if ($record !== null && ! str_contains($latest, '?') && ! SpokenTime::refuses($latest) && $this->choices->names($latest, $date, $time, ClinicTime::today($shop))) {
            $shown = collect($record['options'] ?? [])->filter(fn (array $option): bool => $option['date'] === $date && $option['time'] === $time);

            if ($shown->count() <= 1) {
                return [$doctor ?? $this->bookableDoctors()->first(fn (Doctor $one): bool => $one->id === ($shown->first()['doctor'] ?? null)), null];
            }
        }

        $messages = $conversation->currentMessages();
        $offerAt = null;

        foreach (array_reverse(array_keys($messages)) as $index) {
            if (($messages[$index]['fromShop'] ?? false) && preg_match('/(?<!\d)(?:[01]?\d|2[0-3]):[0-5]\d(?!\d)/', (string) $messages[$index]['text']) === 1) {
                $offerAt = $index;

                break;
            }
        }

        $from = $offerAt ?? 0;

        // The patient's words that asked for the offer count too.
        while ($from > 0 && ! ($messages[$from - 1]['fromShop'] ?? false)) {
            $from--;
        }

        $patient = collect(array_slice($messages, $from))->reject(fn (array $message): bool => (bool) ($message['fromShop'] ?? false))->pluck('text')->implode("\n");
        $offeredTimes = [];

        if ($offerAt !== null) {
            preg_match_all('/(?<!\d)([01]?\d|2[0-3]):([0-5]\d)(?!\d)/', (string) $messages[$offerAt]['text'], $found, PREG_SET_ORDER);
            $offeredTimes = array_map(fn (array $match): string => sprintf('%02d:%s', $match[1], $match[2]), $found);
        }

        $options = is_array($record['options'] ?? null) ? $record['options'] : null;

        // Only what the patient was actually told counts as offered, not everything the app had found.
        if ($options !== null && $offeredTimes !== []) {
            $options = $this->onToldDays($this->shopTextsUpTo($conversation, $offerAt), array_values(array_filter($options, fn (array $option): bool => in_array($option['time'], $offeredTimes, true))));
            $options = $options === [] ? null : $options;
        }

        $same = collect($options ?? [])->filter(fn (array $option): bool => $option['date'] === $date && $option['time'] === $time)->values();

        // The doctor the patient was shown at that time is the one they get, whatever the clinic's own rule would pick.
        if ($doctor === null && $same->count() === 1) {
            $doctor = $this->bookableDoctors()->first(fn (Doctor $one): bool => $one->id === $same->first()['doctor']);
        }

        $chose = $this->choices->chose($patient, ['date' => $date, 'time' => $time, 'doctor' => $doctor?->id, 'name' => $doctor?->name ?? ''], ClinicTime::today($shop), $options, $offeredTimes, $service->name);

        if ($chose) {
            return [$doctor, null];
        }

        return [$doctor, $this->offer($shop, $service, $doctor, $date, $time, $visit, $locale, extras: $extras, why: "Nothing was booked or changed for {$date} {$time}: the patient has not chosen that exact time themselves (a \"yes\", or only their name and number, does not choose one of several times). Offer these times, ask which one they want, and keep the name and number they gave.")];
    }

    /**
     * @param  list<Service>  $extras
     * @return Outcome
     */
    private function refused(BookingRefused $refusal, Shop $shop, Service $service, ?Doctor $doctor, string $date, string $time, ?Appointment $visit, string $locale, array $extras = []): array
    {
        $rules = BookingRules::for($shop);

        // The visits were booked elsewhere with this phone number (this chat's own are checked before). Anyone can type a
        // number, so the chat never shows, cancels or moves them: a person does.
        if ($refusal->reason === 'too_many') {
            return $this->toTeam($this->say('too_many_phone', $locale, ['count' => (string) $rules->maxUpcoming]), told: true);
        }

        if ($refusal->reason === 'patient_busy') {
            return $this->done($this->say('busy', $locale));
        }

        if ($refusal->reason === 'booking_off') {
            return $this->toTeam('');
        }

        if ($refusal->reason === 'too_late') {
            return $this->tooLate($shop, $locale);
        }

        $why = match ($refusal->reason) {
            'too_soon' => "that is too soon: a visit needs at least {$rules->minNoticeMinutes} minutes' notice",
            'too_far' => 'that date is further ahead than patients can book (until '.ClinicTime::addDays(ClinicTime::today($shop), $rules->daysAhead).')',
            'clinic_closed' => 'the clinic is closed then',
            'doctor_off' => 'the doctor is away then',
            'day_full' => 'that doctor has no room left that day',
            default => $this->whyNot($shop, [$service, ...$extras], $doctor, $date, $time, $visit?->id),
        };

        $offer = $this->offer($shop, $service, $doctor, $date, $time, $visit, $locale, extras: $extras, why: "Nothing was booked or changed for {$date} {$time}: {$why}. Say so in a few words and offer other times.");

        // Said by the app's own words too: other times without a word on the one they asked for look like a mistake.
        return $offer['feedback'] === null ? $offer : ['reply' => $this->say('not_then', $locale, ['time' => $time]).' '.$offer['reply']] + $offer;
    }

    /**
     * The free times for Claude to offer: on the asked date, else on the next days that have any.
     *
     * @param  list<Service>  $extras  Further services of the same visit: times where all of them fit one after another
     * @param  array{from?: string|null, to?: string|null}  $window  The part of the day asked for (earliest and latest start)
     * @param  int  $people  How many people the visits are for
     * @return Outcome
     */
    private function offer(Shop $shop, Service $service, ?Doctor $doctor, ?string $date, ?string $time, ?Appointment $visit, string $locale, ?string $why = null, array $extras = [], array $window = [], int $people = 1): array
    {
        $today = ClinicTime::today($shop);
        $last = ClinicTime::addDays($today, BookingRules::for($shop)->daysAhead);

        if ($date !== null && $date > $last) {
            $why ??= "The date they asked for ({$date}) is further ahead than patients can book (until {$last}). Say so.";
        }

        $from = $date !== null && $date >= $today && $date <= $last ? $date : $today;
        $window = array_filter(['from' => $window['from'] ?? null, 'to' => $window['to'] ?? null]);
        $otherDoctors = false;
        $windowEmpty = false;

        // "Tomorrow or Friday", "next week": any of those days will do, and nothing is said about one of them alone.
        $loosely = $this->loosely;
        $fitting = $loosely && $this->fitting !== null ? array_values(array_filter($this->fitting, fn (string $day): bool => $day >= $today && $day <= $last)) : [];
        $noneFits = false;

        $search = function (array $within) use ($shop, $service, $doctor, $from, $today, $last, $date, $visit, $extras, $loosely, $fitting, &$noneFits, &$otherDoctors): array {
            if ($fitting !== []) {
                $days = $this->freeDays($shop, $service, $doctor, min($fitting), max($fitting), null, $visit?->id, $extras, $within, $fitting);
                $noneFits = $days === [];

                if ($days !== []) {
                    return $days;
                }
            }

            $days = $this->freeDays($shop, $service, $doctor, $from, $last, $loosely ? null : $date, $visit?->id, $extras, $within);

            // Nothing from the asked date on: anything sooner is still worth offering.
            if ($days === [] && $from !== $today) {
                $days = $this->freeDays($shop, $service, $doctor, $today, $last, null, $visit?->id, $extras, $within);
            }

            // That doctor has nothing: the others might.
            if ($days === [] && $doctor !== null) {
                $days = $this->freeDays($shop, $service, null, $today, $last, null, $visit?->id, $extras, $within);
                $otherDoctors = $days !== [];
            }

            return $days;
        };

        $days = $search($window);

        // Nothing in the part of the day they asked for: say so, and offer the nearest times of the day instead.
        if ($window !== [] && ($days === [] || $noneFits || (! $loosely && $date !== null && ! isset($days[$date])))) {
            $text = match (true) {
                isset($window['from'], $window['to']) => "between {$window['from']} and {$window['to']}",
                isset($window['from']) => "after {$window['from']}",
                default => "before {$window['to']}",
            };
            $otherDoctors = false;
            $windowEmpty = true;
            $days = $search([]);
            $why ??= 'Nothing is free '.$text.' on '.($loosely ? 'the days they asked for' : ($date ?? 'the coming days')).'. Say so plainly first (do not offer a time outside it as if it fit), then offer the nearest free times below.';
        }

        if ($noneFits) {
            $why ??= 'Nothing is free on the days they asked for ('.(count($fitting) > 3 ? $fitting[0].' to '.$fitting[array_key_last($fitting)] : implode(', ', $fitting)).'). Begin your answer by saying so in a few words, then offer the times below.';
        }

        if ($otherDoctors) {
            $why ??= "{$doctor?->name} has no free time; these are other doctors.";
        }

        if ($days === []) {
            return $this->toTeam($this->say('no_times', $locale));
        }

        // The time they asked for is free: offering others as well only makes "yes" mean nothing.
        $exact = null;

        if ($why === null && $date !== null && $time !== null && isset($days[$date])) {
            $exact = collect($days[$date])->first(fn (Slot $slot): bool => ClinicTime::local($shop, $slot->start)->format('H:i') === $time);
            $days = $exact instanceof Slot ? [$date => [$exact]] : $days;
        }

        $doctors = $this->bookableDoctors()->keyBy('id');
        $limit = intdiv(self::MAX_TIMES, count($days));
        $lines = [];
        $plain = [];
        $free = [];
        $options = [];

        $all = [];

        foreach ($days as $day => $slots) {
            $starts = array_map(fn (Slot $slot): string => ClinicTime::local($shop, $slot->start)->format('H:i'), $slots);

            // Asked for other times, Claude may only say there are none when it has seen them all.
            if (! $exact instanceof Slot) {
                $all[] = "- {$day}: ".implode(', ', $starts);
                $free = [...$free, ...$starts];
            }

            foreach ($this->pick($slots, $shop, $time, min($limit, self::MAX_OFFERED)) as $slot) {
                $at = ClinicTime::local($shop, $slot->start)->format('H:i');
                $name = $doctors[$slot->doctorId]->name;
                $free[] = $at;
                $options[] = ['date' => $day, 'time' => $at, 'doctor' => $slot->doctorId, 'name' => $name];
                $lines[] = "- {$day} ({$this->day($day, $locale)}) {$at}, {$name}";
                $plain[] = ['day' => $day, 'at' => $at, 'name' => $name];
            }
        }

        // The times written to the patient when Claude's own words cannot be used: those nearest the time they asked for.
        $plain = collect($plain)
            ->sortBy(fn (array $one): int => $time === null ? 0 : abs((int) substr($one['at'], 0, 2) * 60 + (int) substr($one['at'], 3) - ((int) substr($time, 0, 2) * 60 + (int) substr($time, 3))))
            ->take(3)->sortBy(fn (array $one): string => $one['day'].$one['at'])
            ->map(fn (array $one): string => "{$this->day($one['day'], $locale)}, {$one['at']} ({$one['name']})")->values()->all();

        // Any of these may be named to the patient, so any of them can be chosen. A time already offered on another day is left out:
        // it would make a plain "11:00" ambiguous.
        if ($all !== []) {
            $selected = array_column($options, 'time');

            foreach ($days as $day => $slots) {
                foreach ($slots as $slot) {
                    $at = ClinicTime::local($shop, $slot->start)->format('H:i');

                    if (! in_array($at, $selected, true)) {
                        $options[] = ['date' => $day, 'time' => $at, 'doctor' => $slot->doctorId, 'name' => $doctors[$slot->doctorId]->name];
                    }
                }
            }

            $options = collect($options)->sortBy(fn (array $option): string => $option['date'].$option['time'])->values()->all();
        }

        $asked = $this->elsewhen && ! $noneFits ? 'They want another day than the ones offered so far, and did not ask about today: say nothing about today (those still have free times: never say one of them is full). Offer the times below, on '.implode(' and ', array_map(fn (string $day): string => $this->day($day, $locale), array_keys($days))).", and name no other day.\n" : '';
        $finish = null;

        if ($why === null && $date !== null) {
            $asked .= match (true) {
                ! isset($days[$date]) && $loosely => '',
                ! isset($days[$date]) => "There is nothing free on {$date}, the day they asked for. Begin your answer by saying so in a few words, then offer the times below.\n",
                $time === null => '',
                collect($days[$date])->contains(fn (Slot $slot): bool => ClinicTime::local($shop, $slot->start)->format('H:i') === $time) => "The time they asked for ({$date} {$time}) is free".($exact instanceof Slot ? '; the visit would finish at '.($finish = ClinicTime::local($shop, $exact->start)->addMinutes($this->minutesOf([$service, ...$extras], $exact, $shop))->format('H:i')).' (say it only when they ask how long it takes or when it ends)' : '').".\n",
                default => "{$date} {$time} cannot be booked: ".$this->whyNot($shop, [$service, ...$extras], $doctor, $date, $time, $visit?->id).". Give that reason in a few words.\n",
            };
        }

        $together = '';

        if ($extras !== []) {
            $first = $doctors[$options[0]['doctor']];
            $names = collect([$service, ...$extras])->map(fn (Service $one): string => $one->name)->implode(', then ');
            $minutes = collect([$service, ...$extras])->sum(fn (Service $one): int => $first->durationFor($one)) + $this->bufferFor($shop, $first) * count($extras);
            $together = "These times are for {$names}, done one after another by the same specialist (about {$minutes} minutes in all, finishing before closing). Say so; never say they happen at the same time.\n"
                .$this->totalLine([$service, ...$extras], $first, $shop);
        }

        if ($people > 1) {
            $together .= "This is for {$people} people, each booked under their own name: two can only be booked at the same time when two specialists are free then, otherwise one right after the other. Never promise the same time; ask for each person's full name and the mobile number if you do not have them.\n";
        }

        $one = count($options) === 1;
        $everything = $all === [] || $one ? '' : 'Every free start'.($window !== [] && ! $windowEmpty ? ' in the part of the day they asked for' : '')." (the times above are only a selection of these):\n".implode("\n", $all)."\n"
            ."When they ask for other times, or for a time not offered yet, name 2 or 3 from this full list that you have not named in this chat. Never say there are no other times while this list has some you have not named.\n";
        $how = match (true) {
            $exact instanceof Slot => 'Now answer the patient: the time they asked for is free. Say so, with the doctor, and ask only whether to book it (do not offer any other time)',
            $one && $visit !== null => "Now answer the patient: only one time is free. Name it with the doctor and ask \"Shall I move it to {$options[0]['time']}?\" (never \"which one suits you\")",
            $one => "Now answer the patient: only one time is free. Name it with the doctor and ask \"Shall I book {$options[0]['time']}?\" (never \"which one suits you\")",
            default => 'Now answer the patient: offer 2 or 3 of these times, each once as "time with name", never the same time or specialist twice and never a list that trails off with "..."; if they are close together pick ones clearly apart (or say the one they asked for is free); then ask which suits them',
        };
        $feedback = ($why !== null ? $why."\n" : '').$asked.$together
            ."Free times for {$service->name} (use the day names as written):\n".implode("\n", $lines)."\n"
            .$everything
            ."Only the times in this message are free.\n"
            .$how
            .($visit === null ? ', and for their name and mobile number if they have not given them' : '')
            .'. When the day or the service differs from the times you offered earlier in this chat, say in a few words why these are different ("for Friday"); never contradict a time offered earlier unless it was taken (then say "that one was just taken"). Nothing is booked yet: never say it is.';

        // The time the patient named may be repeated back to them ("12:00 is taken").
        $refused = $asked !== '' && $time !== null && ! $exact instanceof Slot && isset($days[$date]) ? $this->say('not_then', $locale, ['time' => $time]).' ' : '';
        $fallback = $windowEmpty ? 'window_none' : ($one ? ($visit !== null ? 'free_one_move' : 'free_one') : 'free');

        $times = array_values(array_unique(array_filter([...$free, $time, $finish])));

        return ['reply' => $refused.$this->say($fallback, $locale, ['times' => implode('; ', $plain)]), 'handoff' => null, 'feedback' => $feedback, 'times' => $times, 'options' => $options,
            'nothingOn' => ! $loosely && $date !== null && $date >= $today && $date <= $last && ! isset($days[$date]) ? $date : null];
    }

    /**
     * The patient asked for a day with nothing free: a reply that only offers other days gets a sentence saying so in front.
     *
     * @param  Outcome  $outcome
     */
    public function sayingDayIsFull(string $reply, array $outcome, Shop $shop, string $locale): string
    {
        $date = $outcome['nothingOn'] ?? null;

        if ($date === null) {
            return $reply;
        }

        $ahead = (int) CarbonImmutable::parse(ClinicTime::today($shop), 'UTC')->diffInDays(CarbonImmutable::parse($date, 'UTC'));
        $weekday = fn (string $day): string => preg_split('/[\s,]+/u', mb_strtolower($this->day($day, $locale)))[0];
        $offered = array_map($weekday, array_unique(array_column($outcome['options'] ?? [], 'date')));
        $text = mb_strtolower($reply);

        // Only other days are offered, so a reply that names this one says something about it.
        $named = in_array($ahead, SpokenTime::daysNamed($text), true)
            || preg_match('/(?<![\d:.])'.(int) substr($date, 8).'(?![\d:]|\s*(?:₾|ლარ|gel|лари))/u', $text) === 1
            || (! in_array($weekday($date), $offered, true) && preg_match('/(?<!\p{L})'.preg_quote($weekday($date), '/').'/u', $text) === 1);

        return $named ? $reply : $this->say(match ($ahead) {
            0 => 'full_today',
            1 => 'full_tomorrow',
            2 => 'full_after_tomorrow',
            default => 'full_day',
        }, $locale, ['day' => $this->day($date, $locale)]).' '.$reply;
    }

    /**
     * How long ahead a visit has to be booked, in words.
     */
    private function notice(int $minutes): string
    {
        return $minutes % 60 === 0 ? ($minutes === 60 ? 'an hour' : intdiv($minutes, 60).' hours') : "{$minutes} minutes";
    }

    /**
     * Why a time cannot be booked, so that a visit too long for the rest of the day is never called "taken".
     *
     * @param  list<Service>  $services
     */
    private function whyNot(Shop $shop, array $services, ?Doctor $doctor, string $date, string $time, ?int $ignoreId): string
    {
        $schedule = ClinicSchedule::load($shop, $date, $date);
        $start = ClinicTime::at($shop, $date, $time);
        $doctors = $this->doctorsFor($services, $doctor);
        $reason = fn (Doctor $one, ?int $minutes = null): ?string => $this->slots->problem($schedule, $one, null, $start,
            $minutes ?? collect($services)->sum(fn (Service $service): int => $one->durationFor($service)), BookingAudience::Patient, $ignoreId);
        $reasons = $doctors->map(fn (Doctor $one): ?string => $reason($one));

        return match (true) {
            $start->isPast() => 'that time has already passed',
            $reasons->contains('too_soon') => 'it is too soon: a visit has to be booked at least '.$this->notice(BookingRules::for($shop)->minNoticeMinutes).' ahead',
            $reasons->contains(null) => "it is not taken, but visits start only at set times and {$time} is not one of them",
            $reasons->isNotEmpty() && $reasons->every(fn (?string $one): bool => $one === 'outside_hours') => $doctors->contains(fn (Doctor $one): bool => $reason($one, 5) !== 'outside_hours')
                ? 'it takes too long to finish before closing (it is not taken by anyone)'
                : 'that is outside the working hours (it is not taken by anyone)',
            $reasons->every(fn (?string $one): bool => $one === 'clinic_closed') => 'the clinic is closed then',
            $reasons->every(fn (?string $one): bool => $one === 'doctor_off') => 'the doctor is away then',
            default => 'that time is already taken',
        };
    }

    /**
     * How many minutes these services take one after another with the specialist of this free time.
     *
     * @param  list<Service>  $services
     */
    private function minutesOf(array $services, Slot $slot, Shop $shop): int
    {
        $doctor = $this->bookableDoctors()->firstOrFail(fn (Doctor $one): bool => $one->id === $slot->doctorId);

        return collect($services)->sum(fn (Service $one): int => $doctor->durationFor($one)) + $this->bufferFor($shop, $doctor) * (count($services) - 1);
    }

    /**
     * What several services cost together with this doctor, so the total is never left out or added up wrong.
     *
     * @param  list<Service>  $services
     */
    private function totalLine(array $services, Doctor $doctor, Shop $shop): string
    {
        $prices = collect($services)->map(fn (Service $one): ?int => $doctor->priceFor($one));

        if ($prices->contains(null)) {
            return '';
        }

        $from = collect($services)->contains(fn (Service $one): bool => (bool) $one->price_from) ? 'from ' : '';

        return 'Together they cost '.$from.Money::format((int) $prices->sum(), 'en', $shop->currency()).': always say this total.'."\n";
    }

    private function bufferFor(Shop $shop, Doctor $doctor): int
    {
        return $doctor->buffer_minutes ?? BookingRules::for($shop)->buffer;
    }

    /**
     * Free slots, one per starting time, for the first two days that have any: the asked date alone when it has some.
     *
     * @param  list<Service>  $extras
     * @param  array{from?: string, to?: string}  $window
     * @param  list<string>|null  $only  Look at these days alone
     * @return array<string, list<Slot>>
     */
    private function freeDays(Shop $shop, Service $service, ?Doctor $doctor, string $from, string $to, ?string $asked, ?int $ignoreId, array $extras = [], array $window = [], ?array $only = null): array
    {
        $schedule = ClinicSchedule::load($shop, $from, $to);

        if ($ignoreId !== null) {
            $schedule->forget($ignoreId);
        }

        $days = [];

        foreach ($only ?? ClinicTime::dates($from, $to) as $date) {
            $slots = $this->daySlots($schedule, $service, $doctor?->id, $date, $extras)
                ->filter(function (Slot $slot) use ($shop, $window): bool {
                    $at = ClinicTime::local($shop, $slot->start)->format('H:i');

                    return $at >= ($window['from'] ?? '00:00') && $at <= ($window['to'] ?? '23:59');
                });

            if ($slots->isEmpty()) {
                continue;
            }

            $days[$date] = $slots->unique(fn (Slot $slot): int => $slot->start->getTimestamp())->values()->all();

            if ($date === $asked || count($days) === 2) {
                break;
            }
        }

        return $days;
    }

    /**
     * One day's free slots of the first service; with further services, only those where all of them fit one after
     * another (with the specialist's gap between visits) inside the same working hours.
     *
     * @param  list<Service>  $extras
     * @return Collection<int, Slot>
     */
    private function daySlots(ClinicSchedule $schedule, Service $service, ?int $doctorId, string $date, array $extras = []): Collection
    {
        $services = [$service, ...$extras];

        return $schedule->doctors()
            ->toBase()
            ->filter(fn (Doctor $doctor): bool => $doctorId === null || $doctor->id === $doctorId)
            ->values()
            ->flatMap(function (Doctor $doctor) use ($schedule, $service, $date, $extras, $services): array {
                $slots = $this->slots->slots($schedule, $service, $doctor, $date, BookingAudience::Patient);

                if ($extras === []) {
                    return $slots;
                }

                if (! collect($services)->every(fn (Service $one): bool => $doctor->offers($one))
                    || ($doctor->daily_limit !== null && count($schedule->visits($doctor->id, $date)) + count($services) > $doctor->daily_limit)) {
                    return [];
                }

                $minutes = collect($services)->sum(fn (Service $one): int => $doctor->durationFor($one)) + $schedule->buffer($doctor) * count($extras);

                return array_values(array_filter($slots, fn (Slot $slot): bool => $this->slots->problem($schedule, $doctor, null, $slot->start, $minutes, BookingAudience::Patient) === null));
            })
            ->sortBy(fn (Slot $slot): array => [$slot->start->getTimestamp(), $slot->doctorId])
            ->values();
    }

    /**
     * @param  list<Service>  $extras
     */
    private function freeAt(Shop $shop, Service $service, CarbonImmutable $start, ?int $doctorId = null, ?int $ignoreId = null, array $extras = []): ?Slot
    {
        $date = ClinicTime::date($shop, $start);
        $schedule = ClinicSchedule::load($shop, $date, $date);

        if ($ignoreId !== null) {
            $schedule->forget($ignoreId);
        }

        return $this->daySlots($schedule, $service, $doctorId, $date, $extras)->first(fn (Slot $slot): bool => $slot->start->equalTo($start));
    }

    /**
     * A few of a day's times: those nearest the asked time, else spread over the day. Times are clearly apart (an hour,
     * or the length of the visit when that is longer): "10:20 and 10:30" are one choice, not two.
     *
     * @param  list<Slot>  $slots
     * @return list<Slot>
     */
    private function pick(array $slots, Shop $shop, ?string $time, int $limit): array
    {
        if ($time !== null) {
            $ordered = collect($slots)
                ->sortBy(fn (Slot $slot): int => abs($slot->start->getTimestamp() - ClinicTime::at($shop, ClinicTime::date($shop, $slot->start), $time)->getTimestamp()))
                ->values()->all();
        } elseif (count($slots) <= $limit) {
            $ordered = $slots;
        } else {
            $ordered = array_map(fn (int $index): Slot => $slots[(int) round($index * (count($slots) - 1) / max(1, $limit - 1))], range(0, $limit - 1));
            $ordered = [...$ordered, ...array_filter($slots, fn (Slot $slot): bool => ! in_array($slot, $ordered, true))];
        }

        foreach ([max(60, $slots === [] ? 0 : (int) ($slots[0]->start->diffInMinutes($slots[0]->end, true))), 30] as $gap) {
            $picked = [];

            foreach ($ordered as $slot) {
                if (count($picked) >= $limit) {
                    break;
                }

                if (collect($picked)->every(fn (Slot $one): bool => abs($one->start->getTimestamp() - $slot->start->getTimestamp()) >= $gap * 60)) {
                    $picked[] = $slot;
                }
            }

            if (count($picked) >= min(2, count($slots)) || $gap === 30) {
                break;
            }
        }

        usort($picked, fn (Slot $a, Slot $b): int => $a->start->getTimestamp() <=> $b->start->getTimestamp());

        return $picked;
    }

    /**
     * This chat has the most upcoming visits one person can have: which ones, and what can be done.
     *
     * @return Outcome
     */
    private function tooMany(ChatConversation $conversation, Shop $shop, string $locale): array
    {
        $visits = $this->visits($conversation)->map(function (Appointment $one) use ($shop, $locale): string {
            $at = ClinicTime::local($shop, $one->starts_at);

            return "{$one->service_name}, {$this->day($at->toDateString(), $locale)}, {$at->format('H:i')}";
        })->implode('; ');

        return $this->done($this->say('too_many', $locale, ['count' => (string) BookingRules::for($shop)->maxUpcoming, 'visits' => $visits]));
    }

    /**
     * This chat's upcoming visits, soonest first. Never looked up by a name or phone the patient typed.
     *
     * @return Collection<int, Appointment>
     */
    private function visits(ChatConversation $conversation): Collection
    {
        return Appointment::query()
            ->with('doctor')
            ->where('chat_conversation_id', $conversation->id)
            ->whereIn('status', AppointmentStatus::upcoming())
            ->where('starts_at', '>', now())
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get()
            ->toBase();
    }

    /**
     * @return Collection<int, Doctor>
     */
    private function bookableDoctors(): Collection
    {
        return Doctor::query()
            ->where('is_active', true)
            ->where('accepts_bookings', true)
            ->whereHas('services', fn ($query) => $query->where('is_active', true))
            ->with('services')
            ->orderBy('position')->orderBy('id')
            ->get()
            ->toBase();
    }

    /**
     * The one whose name Claude wrote: exactly, else the only one containing it (or contained in it).
     *
     * @param  Collection<int, Service>|Collection<int, Doctor>  $models
     */
    private function named(Collection $models, string $name): Service|Doctor|null
    {
        $plain = fn (string $value): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
        $wanted = $plain($name);

        if ($wanted === '') {
            return null;
        }

        $exact = $models->first(fn (Service|Doctor $one): bool => $plain($one->name) === $wanted);

        if ($exact !== null) {
            return $exact;
        }

        // The model sometimes slips Latin letters into a Georgian name ("სalონის წმენდა").
        if (preg_match('/\p{Georgian}/u', $wanted) === 1 && preg_match('/[a-z]/', $wanted) === 1) {
            $mended = $plain(PatientName::clean($wanted));
            $same = $models->first(fn (Service|Doctor $one): bool => $plain($one->name) === $mended);

            if ($same !== null) {
                return $same;
            }
        }

        // "ნიკა ბერიძე" for a specialist whose profile says "Nika Beridze", or the other way round.
        $spoken = $models->filter(fn (Service|Doctor $one): bool => PatientName::soundsLike($one->name, $name));

        if ($spoken->count() === 1) {
            return $spoken->first();
        }

        $close = $models->filter(fn (Service|Doctor $one): bool => str_contains($plain($one->name), $wanted) || str_contains($wanted, $plain($one->name)));

        return $close->count() === 1 ? $close->first() : null;
    }

    /**
     * What the client has written since the business last answered.
     */
    private function latestClientText(ChatConversation $conversation): string
    {
        $texts = [];

        foreach (array_reverse($conversation->currentMessages()) as $message) {
            if ($message['fromShop'] ?? false) {
                break;
            }

            $texts[] = (string) ($message['text'] ?? '');
        }

        return implode("\n", array_reverse($texts));
    }

    /**
     * The part of the day a client's words ask for, in Georgian, Georgian in Latin letters and English: an exact "after 6"
     * wins over "evening" (17:00), "morning" ends at 12:00, "afternoon" is 12:00 to 17:00. Neither bound set means no part of the day.
     *
     * @return array{from: string|null, to: string|null}
     */
    public static function windowIn(string $text): array
    {
        $text = mb_strtolower($text);
        $hour = self::clockHour(...);

        if (preg_match('/(?<![\d:])(\d{1,2})(?::00)?\s*-?\s*(?:ის|is|საათის|saatis|saatze)?\s*(?:შემდეგ|shemdeg|shemdgom)/u', $text, $match) === 1 && (int) $match[1] <= 23) {
            return ['from' => $hour($match[1]), 'to' => null];
        }

        if (preg_match('/\bafter\s+(\d{1,2})(?::00)?\s*(am|pm)?\b/u', $text, $match) === 1 && (int) $match[1] <= 23) {
            return ['from' => $hour($match[1], $match[2] ?? ''), 'to' => null];
        }

        if (preg_match('/(?<![\d:])(\d{1,2})(?::00)?\s*-?\s*(?:მდე|mde)|\bbefore\s+(\d{1,2})(?::00)?\s*(am|pm)?\b/u', $text, $match) === 1) {
            $number = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');

            if ((int) $number >= 1 && (int) $number <= 23) {
                return ['from' => null, 'to' => $hour($number, $match[3] ?? '')];
            }
        }

        return match (true) {
            preg_match('/საღამო|saghamo|sagamo|evening|\btonight\b/u', $text) === 1 => ['from' => '17:00', 'to' => null],
            preg_match('/შუადღ|ლანჩ|shuadghe|shuadge|lunch|afternoon/u', $text) === 1 => ['from' => '12:00', 'to' => '17:00'],
            preg_match('/დილა|დილით|დილის|dilit|dilas|dila\b|morning/u', $text) === 1 => ['from' => null, 'to' => '11:59'],
            default => ['from' => null, 'to' => null],
        };
    }

    /**
     * "6" is 18:00 and "11" is 11:00: a bare hour up to 8 means the afternoon, as clients mean it ("after 6"); "am" and "pm" decide when written.
     */
    private static function clockHour(string $number, string $suffix = ''): string
    {
        $hour = (int) $number;
        $hour = match (true) {
            $suffix === 'pm' && $hour < 12 => $hour + 12,
            $suffix === '' && $hour >= 1 && $hour <= 8 => $hour + 12,
            default => $hour,
        };

        return sprintf('%02d:00', $hour);
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function field(array $action, string $key): string
    {
        return is_string($action[$key] ?? null) ? trim($action[$key]) : '';
    }

    private function date(string $value): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return $value;
    }

    private function time(string $value): ?string
    {
        return preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $value, $parts) === 1 ? sprintf('%02d:%s', $parts[1], $parts[2]) : null;
    }

    private function day(string $date, string $locale): string
    {
        $day = CarbonImmutable::parse($date, 'UTC')->locale($locale);

        // Georgian says "ოთხშაბათს 10 თებერვალს": the weekday and the month in the dative, no comma, so that a reply stays light on commas.
        if ($locale === 'ka') {
            $weekdays = [1 => 'ორშაბათს', 'სამშაბათს', 'ოთხშაბათს', 'ხუთშაბათს', 'პარასკევს', 'შაბათს', 'კვირას'];
            $months = [1 => 'იანვარს', 'თებერვალს', 'მარტს', 'აპრილს', 'მაისს', 'ივნისს', 'ივლისს', 'აგვისტოს', 'სექტემბერს', 'ოქტომბერს', 'ნოემბერს', 'დეკემბერს'];

            return $weekdays[$day->dayOfWeekIso].' '.$day->day.' '.$months[$day->month];
        }

        return $day->translatedFormat('l, j F');
    }

    /**
     * The confirmation of every visit booked together, the address said once.
     *
     * @param  Collection<int, Appointment>  $visits
     */
    private function confirmations(Collection $visits, Shop $shop, string $locale): string
    {
        $visits = $visits->values();

        return $visits->map(fn (Appointment $visit, int $index): string => $this->confirmation('booked', $visit, $shop, $locale, address: false))->implode(' ')
            .$this->totalOf($visits, $shop, $locale)
            .$this->closing($visits->last(), $shop, $locale);
    }

    private function confirmation(string $what, Appointment $appointment, Shop $shop, string $locale, bool $address = true): string
    {
        $at = ClinicTime::local($shop, $appointment->starts_at);
        $kind = $what !== 'cancelled' && $appointment->status === AppointmentStatus::Pending ? 'pending' : $what;
        $reply = $this->say($kind, $locale, [
            'service' => (string) $appointment->service_name,
            'doctor' => (string) Doctor::query()->find($appointment->doctor_id)?->name,
            'date' => $this->day($at->toDateString(), $locale),
            'time' => $at->format('H:i'),
        ]);

        if ($what === 'booked' && $shop->isAppointments() && $appointment->price !== null) {
            $reply .= ' '.$this->summary($appointment, $shop, $locale);
        }

        if ($address && in_array($what, ['booked', 'moved'], true)) {
            return $reply.$this->closing($appointment, $shop, $locale);
        }

        return $address && $what !== 'cancelled' && filled($shop->address) ? $reply.' '.$this->say('address', $locale, ['address' => rtrim($shop->address, '.')]) : $reply;
    }

    /**
     * The end of a confirmation: where to come and how to cancel.
     */
    private function closing(Appointment $appointment, Shop $shop, string $locale): string
    {
        return (filled($shop->address) ? ' '.$this->say('address', $locale, ['address' => rtrim($shop->address, '.')]) : '')
            .' '.$this->cancelHint($appointment, $shop, $locale);
    }

    /**
     * What several services booked together cost in all, wherever the price of each is written.
     *
     * @param  Collection<int, Appointment>  $visits
     */
    private function totalOf(Collection $visits, Shop $shop, string $locale): string
    {
        if ($visits->count() < 2 || ! $shop->isAppointments() || $visits->contains(fn (Appointment $visit): bool => $visit->price === null)) {
            return '';
        }

        return ' '.$this->say('total', $locale, ['price' => $this->money((int) $visits->sum('price'), $shop, $locale)]);
    }

    private function money(int $amount, Shop $shop, string $locale): string
    {
        $price = Money::format($amount, $locale === 'ka' ? 'ka' : 'en', $shop->currency());

        return $locale === 'ka' ? str_replace("\u{20BE}", 'ლარი', $price) : $price;
    }

    /**
     * How to cancel from the chat: write it here, or tap the link (it shows the visit with a Cancel button).
     */
    private function cancelHint(Appointment $appointment, Shop $shop, string $locale): string
    {
        $url = ManageLink::urlFor($appointment);
        $booking = $shop->isAppointments();

        return $booking
            ? __('To cancel, just write "cancel my booking" here, or use this link: :url', ['url' => $url], $locale)
            : __('To cancel, just write "cancel my appointment" here, or use this link: :url', ['url' => $url], $locale);
    }

    /**
     * What was booked in numbers (price, length, the name on it), so a wrong service or name is seen at once.
     */
    private function summary(Appointment $appointment, Shop $shop, string $locale): string
    {
        $minutes = (string) max(1, (int) $appointment->starts_at->diffInMinutes($appointment->ends_at, true));
        $price = $this->money((int) $appointment->price, $shop, $locale);

        return __('Price: :price, about :minutes minutes, under the name :name. Tell me if anything is wrong and I will change it.', ['price' => $price, 'minutes' => $minutes, 'name' => (string) $appointment->patient_name], $locale);
    }

    /**
     * The app's own words, in the patient's language (ka, en or ru).
     *
     * @param  array<string, string>  $values
     */
    private function say(string $what, string $locale, array $values = []): string
    {
        $english = match ($what) {
            'booked' => 'You are booked: :service with :doctor, :date at :time.',
            'pending' => 'I have noted your visit: :service with :doctor, :date at :time. The clinic will confirm it.',
            'moved' => 'Your visit is moved: :service with :doctor, :date at :time.',
            'cancelled' => 'Your visit is cancelled: :service, :date at :time.',
            'address' => 'Address: :address.',
            'need_contact' => 'To book the visit, please write your name and mobile number.',
            'need_name' => 'To book the visit, please write your name.',
            'need_phone' => 'To book the visit, please write your mobile number.',
            'corrected' => 'Corrected: :service, :date at :time, under the name :name, phone :phone.',
            'see_you' => 'See you on :date at :time 😊',
            'cancelled_noted' => 'All right. Write to us whenever you want to book again 😊',
            'other_not_booked' => ':service at :time is not booked yet.',
            'total' => 'Total for everything: :price.',
            'kept' => 'Your visit stays as it is: :service, :date at :time.',
            'not_then' => 'I cannot book :time.',
            'group_too_big' => 'I can book at most :count people at a time here. Which of you shall I book?',
            'full_today' => 'There are no free times for this today.',
            'full_tomorrow' => 'There are no free times for this tomorrow.',
            'full_after_tomorrow' => 'There are no free times for this the day after tomorrow.',
            'full_day' => 'There are no free times for this on :day.',
            'free' => 'Free times: :times. Which one suits you?',
            'free_one' => 'Free time: :times. Shall I book it?',
            'free_one_move' => 'Free time: :times. Shall I move your visit there?',
            'window_none' => 'Nothing is free at that time of day. The nearest free times: :times. Which one suits you?',
            'no_times' => 'I am sorry, there is no free time for this in the coming days.',
            'team_books' => 'The team books this service: please write the day and time that suit you.',
            'too_many' => 'You already have the most upcoming visits one person can book (:count): :visits. I can cancel or move one of them if you like.',
            'too_many_phone' => 'There are already :count upcoming visits on this phone number, which is the limit. To protect privacy I cannot show them here. I have passed your message to our team, and they will help you.',
            'busy' => 'You already have a visit at that time, so I cannot book another one then. Would you like a different time?',
            'bad_phone' => 'That number does not look like a mobile number. Please write it again, for example 5xx xxx xxx.',
            'already_cancelled' => 'That visit is already cancelled. Is there anything else I can do for you?',
            'which_service' => 'Which service would you like to book?',
            'not_found' => 'I cannot find that visit in this chat. Which visit do you mean?',
            'too_late' => 'Changes and cancellations need at least :hours hours\' notice, and your visit is sooner than that, so I cannot change it here. I have told our team and they will contact you about it.',
            'booked_for' => ':name is booked: :service with :doctor, :date at :time.',
            'pending_for' => 'I have noted :name\'s visit: :service with :doctor, :date at :time. The clinic will confirm it.',
            'group_apart' => 'The visits follow one another because not everyone could be booked at the same time.',
            'need_names' => 'Please write the full name of each person, so that I can book every visit under their own name.',
            'group_partial_day' => 'I could not find a time for :name on that day. Which other day suits you?',
            'group_limit' => 'You can have :count upcoming visits at most, so :name could not be booked. I can cancel or move one of the visits if you like.',
            'too_many_group' => 'You can have :count upcoming visits at most and you already have :have, so I cannot book :people more now. Tell me which of them to book, or I can cancel or move one of the existing visits.',
            'one_by_one' => 'Please book one person at a time when each wants several services.',
            'partial' => 'The next one, :service, could not be booked right after it: I have told our team and they will contact you about it.',
            default => 'Your visit is not booked yet. Please write the day and time you want, your name and mobile number.',
        };

        return __($english, $values, $locale);
    }

    /**
     * A name written in small Latin letters ("dato") with its capitals.
     */
    private function capitalised(string $name): string
    {
        return preg_match('/^[a-z\x{2019}\' -]+$/u', $name) === 1 ? ucwords($name) : $name;
    }

    /**
     * @return Outcome
     */
    private function done(string $reply): array
    {
        return ['reply' => $reply, 'handoff' => null, 'feedback' => null, 'times' => []];
    }

    /**
     * @return Outcome
     */
    private function toTeam(string $reply, bool $told = false): array
    {
        return ['reply' => $reply, 'handoff' => HandoffReason::Requested, 'feedback' => null, 'times' => [], 'told' => $told];
    }

    /**
     * A change or cancellation inside the notice window: one message with the rule (the shop's own hours), that the team
     * has been told, and what comes next; the app's usual handover line is not added to it.
     *
     * @return Outcome
     */
    private function tooLate(Shop $shop, string $locale): array
    {
        return $this->toTeam($this->say('too_late', $locale, ['hours' => (string) BookingRules::for($shop)->cancelNoticeHours]), told: true);
    }

    /**
     * @return Outcome
     */
    private function retry(string $feedback, string $fallback): array
    {
        return ['reply' => $fallback, 'handoff' => null, 'feedback' => $feedback, 'times' => []];
    }
}
