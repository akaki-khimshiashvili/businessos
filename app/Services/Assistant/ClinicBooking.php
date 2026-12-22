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
 * @phpstan-type Outcome array{reply: string, handoff: HandoffReason|null, feedback: string|null, times: list<string>, options?: list<array{date: string, time: string, doctor: int|null, name: string}>, told?: bool}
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

        return "Today is {$this->day($today, 'en')} ({$today}); tomorrow is {$this->day($tomorrow, 'en')} ({$tomorrow}): use exactly these dates and weekdays, never work out a weekday yourself and never correct yourself in a reply (no \"wait\", \"actually\", \"sorry, tomorrow is\").\n"
            ."Patients can book up to {$last} (say \"bookings are open until {$last}\" when they ask for a later date). Dates: {$calendar}.\n"
            .$this->workingHours($shop)
            .$this->closedDays($shop)
            .$this->nextFreeDays($shop)
            .$this->namedDays($latest, $today)
            .($visits->isEmpty() ? 'Visits booked from this chat: none. There is nothing here to cancel or move: if they mean a visit booked some other way, hand off with "requested" at once (do not ask them its date); if they are only giving up on booking now, say that is fine.' : "Visits booked from this chat (already done):\n".$visits->implode("\n"));
    }

    /**
     * The dates of the weekdays the patient just named: the quick model mixes them up, above all in Latin letters
     * ("samshabats" is Tuesday, not Saturday).
     */
    private function namedDays(string $text, string $today): string
    {
        preg_match_all('/(ორ|სამ|ოთხ|ხუთ)?\s?შაბათ|პარასკევ|\b(ort?|sam|ot?(?:x|kh|h)|(?:x|kh|h)ut)?\s?shabat|\bparaske/iu', mb_strtolower($text), $matches, PREG_SET_ORDER);

        $days = collect($matches)->map(function (array $match) use ($today): string {
            $prefix = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');
            $weekday = match (true) {
                str_starts_with($match[0], 'პარასკ'), str_starts_with($match[0], 'paraske') => 5,
                $prefix === '' => 6,
                $prefix === 'ორ', str_starts_with($prefix, 'or') => 1,
                $prefix === 'სამ', $prefix === 'sam' => 2,
                $prefix === 'ოთხ', str_starts_with($prefix, 'o') => 3,
                default => 4,
            };
            $date = CarbonImmutable::parse($today, 'UTC');
            $date = $date->addDays(($weekday - $date->dayOfWeekIso + 7) % 7)->toDateString();

            return "\"{$match[0]}\" is {$this->day($date, 'en')} ({$date})";
        })->unique();

        return $days->isEmpty() ? '' : 'Weekdays in the latest message: '.$days->implode('; ').".\n";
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
        $date = $this->resolvedDate($this->date($this->field($action, 'date')), $latest, $shop);
        $time = $this->time($this->field($action, 'time'));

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
                $type = $type === 'find_times' && $visit === null && $this->field($action, 'name') !== '' && $this->field($action, 'phone') !== '' ? 'book' : $type;
            }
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

            return $this->cancel($visit, $date, $time, $shop, $locale);
        }

        // One message that gives the exact time together with a name and a number is a request to book, not a question.
        // The model sometimes leaves the name and number out of the action it filled for such a message: they are read from the words.
        if ($type === 'find_times' && $visit === null && $date !== null && $time !== null) {
            $action = $this->withContactFromMessage($action, $conversation);

            if ($this->bookingAsked($action, $conversation)) {
                $type = 'book';
            }
        }

        if ($type === 'move' && $visit === null) {
            return $this->retry('Nothing was moved: that number is not one of the visits booked from this chat. If they mean a visit that is not listed, say the team will help with it.', $this->say('not_found', $locale));
        }

        // A visit being moved keeps its service.
        $service = $visit?->service_id !== null && $type !== 'book'
            ? Service::query()->find($visit->service_id)
            : $this->named(Service::query()->where('is_active', true)->get()->toBase(), $this->field($action, 'service'));

        // The model sometimes leaves the service empty once the patient has moved on to their name and number: the service the
        // times were offered for is still the one they mean.
        if (! $service instanceof Service && $this->field($action, 'service') === '') {
            $offered = Cache::get($this->offerKey($conversation));
            $service = is_array($offered) && isset($offered['service']) ? Service::query()->where('is_active', true)->find($offered['service']) : null;
        }

        if (! $service instanceof Service) {
            return $this->retry('Nothing was done: no service has that name. Ask which service they want, using the names in the list.', $this->say('which_service', $locale));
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

                $extras[] = $extra;
            }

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

        $outcome = match ($type) {
            'book' => $this->book($action, $conversation, $shop, $service, $doctor, $date, $time, $locale, $extras),
            'move' => $this->move($visit, $conversation, $shop, $service, $doctor, $date, $time, $locale),
            default => $this->offer($shop, $service, $doctor, $date, $time, $visit, $locale, extras: $extras, window: $window, people: 1 + count($this->otherPeople($action))),
        };

        // What was just offered is what a later "yes" or "the second one" refers to.
        if (isset($outcome['options'])) {
            Cache::put($this->offerKey($conversation), ['service' => $service->id, 'options' => $outcome['options']], now()->addDay());
        }

        return $outcome;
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
        $name = mb_substr($this->field($action, 'visit_for_name') !== '' ? PatientName::asWritten(PatientName::clean($this->field($action, 'visit_for_name')), $written) : $contactName, 0, 120);
        $rawPhone = $this->field($action, 'phone');
        $phone = PhoneNormalizer::normalizeMobile($rawPhone);

        if ($phone === null && preg_replace('/\D/', '', $rawPhone) !== '') {
            return $this->done($this->say('bad_phone', $locale));
        }

        if ($name === '' || $phone === null) {
            return $this->done($this->say('need_contact', $locale));
        }

        $start = ClinicTime::at($shop, $date, $time);

        if (($others = $this->otherPeople($action)) !== []) {
            return $this->bookPeople($action, $conversation, $shop, $service, $doctor, $start, $name, $phone, $others, $extras, $locale);
        }

        // A retried job, or a second "yes": the visit is already there, so it is only confirmed again.
        $existing = fn (): ?Appointment => $this->visits($conversation)->first(fn (Appointment $visit): bool => $visit->service_id === $service->id && $visit->starts_at->equalTo($start));

        if (($booked = $existing()) !== null) {
            return $this->done($this->confirmations($this->chain($conversation, $booked, count($extras)), $shop, $locale));
        }

        // Counted per chat too: giving another phone number does not allow more visits.
        if ($this->visits($conversation)->count() + count($extras) >= BookingRules::for($shop)->maxUpcoming) {
            return $this->done($this->say('too_many', $locale, ['count' => (string) BookingRules::for($shop)->maxUpcoming]));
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

        return $this->done($this->confirmation('moved', $moved, $shop, $locale));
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
     * The date as the client means it: "tomorrow" is always tomorrow (the model sometimes answers with today), and a past
     * day and month (15 March in December) is the next time it comes round.
     */
    private function resolvedDate(?string $date, string $text, Shop $shop): ?string
    {
        $today = ClinicTime::today($shop);
        $text = mb_strtolower($text);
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
            return [];
        }

        $text = mb_strtolower($text);
        $first = preg_match('/პირველ|ადრეულ|უადრეს|pirvel|first|earliest|soonest|перв|ранн|ближайш/u', $text) === 1;
        $yes = preg_match('/(?<![\p{L}])(?:yes|yep|yeah|ok|okay|sure|book it|move it|that one|that works|დიახ|ჰო|ხო|კი|კარგი|diax|diakh|ki|ho|xo|kargi|да|ага|хорошо|давайте)(?![\p{L}])/u', $text) === 1;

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
     * The offered times of this chat that the patient was actually told (not everything the app had found), in order.
     *
     * @return list<array{date: string, time: string, doctor: int|null, name: string}>
     */
    private function toldOptions(ChatConversation $conversation, mixed $record): array
    {
        $options = is_array($record) && is_array($record['options'] ?? null) ? array_values($record['options']) : [];

        foreach (array_reverse($conversation->currentMessages()) as $message) {
            if (($message['fromShop'] ?? false) && preg_match_all('/(?<!\d)([01]?\d|2[0-3]):([0-5]\d)(?!\d)/', (string) ($message['text'] ?? ''), $found, PREG_SET_ORDER) > 0) {
                $told = array_map(fn (array $match): string => sprintf('%02d:%s', $match[1], $match[2]), $found);
                $narrowed = array_values(array_filter($options, fn (array $option): bool => in_array($option['time'], $told, true)));

                return $narrowed === [] ? $options : $narrowed;
            }
        }

        return $options;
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

            return [$doctor, $this->retry("Nothing was booked or changed: the free times in this chat were for \"{$offered}\", but this action says \"{$service->name}\". Keep the service the patient asked for. If they really want another service, look up its times first (find_times); otherwise use \"{$offered}\".", $this->say('which_service', $locale))];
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
            $options = array_values(array_filter($options, fn (array $option): bool => in_array($option['time'], $offeredTimes, true)));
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

        // Too many or overlapping visits are handed over without a word: whose visits those are is not this chat's business.
        if ($refusal->reason === 'too_many') {
            return $this->done($this->say('too_many', $locale, ['count' => (string) $rules->maxUpcoming]));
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
            default => 'that time is not free',
        };

        return $this->offer($shop, $service, $doctor, $date, $time, $visit, $locale, extras: $extras, why: "Nothing was booked or changed for {$date} {$time}: {$why}. Say so in a few words and offer other times.");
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

        $search = function (array $within) use ($shop, $service, $doctor, $from, $today, $last, $date, $visit, $extras, &$otherDoctors): array {
            $days = $this->freeDays($shop, $service, $doctor, $from, $last, $date, $visit?->id, $extras, $within);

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
        if ($window !== [] && ($days === [] || ($date !== null && ! isset($days[$date])))) {
            $text = match (true) {
                isset($window['from'], $window['to']) => "between {$window['from']} and {$window['to']}",
                isset($window['from']) => "after {$window['from']}",
                default => "before {$window['to']}",
            };
            $otherDoctors = false;
            $windowEmpty = true;
            $days = $search([]);
            $why ??= 'Nothing is free '.$text.' on '.($date ?? 'the coming days').'. Say so plainly first (do not offer a time outside it as if it fit), then offer the nearest free times below.';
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

        foreach ($days as $day => $slots) {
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

        $asked = '';

        if ($why === null && $date !== null) {
            $asked = match (true) {
                ! isset($days[$date]) => "There is nothing free on {$date}.\n",
                $time === null => '',
                collect($days[$date])->contains(fn (Slot $slot): bool => ClinicTime::local($shop, $slot->start)->format('H:i') === $time) => "The time they asked for ({$date} {$time}) is free.\n",
                default => "{$date} {$time} is not free.\n",
            };
        }

        $together = '';

        if ($extras !== []) {
            $first = $doctors[$options[0]['doctor']];
            $names = collect([$service, ...$extras])->map(fn (Service $one): string => $one->name)->implode(', then ');
            $minutes = collect([$service, ...$extras])->sum(fn (Service $one): int => $first->durationFor($one)) + $this->bufferFor($shop, $first) * count($extras);
            $together = "These times are for {$names}, done one after another by the same specialist (about {$minutes} minutes in all, finishing before closing). Say so; never say they happen at the same time.\n";
        }

        if ($people > 1) {
            $together .= "This is for {$people} people, each booked under their own name: two can only be booked at the same time when two specialists are free then, otherwise one right after the other. Never promise the same time; ask for each person's full name and the mobile number if you do not have them.\n";
        }

        $one = count($options) === 1;
        $how = match (true) {
            $exact instanceof Slot => 'Now answer the patient: the time they asked for is free. Say so, with the doctor, and ask only whether to book it (do not offer any other time)',
            $one && $visit !== null => "Now answer the patient: only one time is free. Name it with the doctor and ask \"Shall I move it to {$options[0]['time']}?\" (never \"which one suits you\")",
            $one => "Now answer the patient: only one time is free. Name it with the doctor and ask \"Shall I book {$options[0]['time']}?\" (never \"which one suits you\")",
            default => 'Now answer the patient: offer 2 or 3 of these times, each once as "time with name", never the same time or specialist twice and never a list that trails off with "..."; if they are close together pick ones clearly apart (or say the one they asked for is free); then ask which suits them',
        };
        $feedback = ($why !== null ? $why."\n" : '').$asked.$together
            ."Free times for {$service->name} (only these are free; use the day names as written):\n".implode("\n", $lines)."\n"
            .$how
            .($visit === null ? ', and for their name and mobile number if they have not given them' : '')
            .'. When the day or the service differs from the times you offered earlier in this chat, say in a few words why these are different ("for Friday"); never contradict a time offered earlier unless it was taken (then say "that one was just taken"). Nothing is booked yet: never say it is.';

        // The time the patient named may be repeated back to them ("12:00 is taken").
        $fallback = $windowEmpty ? 'window_none' : ($one ? ($visit !== null ? 'free_one_move' : 'free_one') : 'free');

        return ['reply' => $this->say($fallback, $locale, ['times' => implode('; ', $plain)]), 'handoff' => null, 'feedback' => $feedback, 'times' => array_values(array_unique($time !== null ? [...$free, $time] : $free)), 'options' => $options];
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
     * @return array<string, list<Slot>>
     */
    private function freeDays(Shop $shop, Service $service, ?Doctor $doctor, string $from, string $to, ?string $asked, ?int $ignoreId, array $extras = [], array $window = []): array
    {
        $schedule = ClinicSchedule::load($shop, $from, $to);

        if ($ignoreId !== null) {
            $schedule->forget($ignoreId);
        }

        $days = [];

        foreach (ClinicTime::dates($from, $to) as $date) {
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

        return $visits->map(fn (Appointment $visit, int $index): string => $this->confirmation('booked', $visit, $shop, $locale, address: $index === $visits->count() - 1))->implode(' ');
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
            $reply .= filled($shop->address) ? ' '.$this->say('address', $locale, ['address' => rtrim($shop->address, '.')]) : '';
            $reply .= ' '.$this->cancelHint($appointment, $shop, $locale);

            return $reply;
        }

        return $address && $what !== 'cancelled' && filled($shop->address) ? $reply.' '.$this->say('address', $locale, ['address' => rtrim($shop->address, '.')]) : $reply;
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
        $price = Money::format((int) $appointment->price, $locale === 'ka' ? 'ka' : 'en', $shop->currency());
        $price = $locale === 'ka' ? str_replace("\u{20BE}", 'ლარი', $price) : $price;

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
            'free' => 'Free times: :times. Which one suits you?',
            'free_one' => 'Free time: :times. Shall I book it?',
            'free_one_move' => 'Free time: :times. Shall I move your visit there?',
            'window_none' => 'Nothing is free at that time of day. The nearest free times: :times. Which one suits you?',
            'no_times' => 'I am sorry, there is no free time for this in the coming days.',
            'team_books' => 'The team books this service: please write the day and time that suit you.',
            'too_many' => 'You already have :count upcoming visits, which is the limit. I can cancel or move one of them if you like.',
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
