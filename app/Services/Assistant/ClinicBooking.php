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
use App\Support\BookingRules;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * What the assistant does in a clinic's calendar: it offers free times, books, moves and cancels. Claude only says what
 * the patient wants (the "action" of its answer); everything is checked and done here, and the confirmation is written
 * here, never by the model. A chat only ever sees and changes the visits booked from that same chat.
 *
 * @phpstan-type Outcome array{reply: string, handoff: HandoffReason|null, feedback: string|null, times: list<string>, options?: list<array{date: string, time: string, doctor: int|null, name: string}>}
 */
class ClinicBooking
{
    /** Most doctors whose working hours are spelled out for Claude. */
    private const MAX_HOURS_DOCTORS = 15;

    /** Most free times Claude is given to choose from. */
    private const MAX_TIMES = 8;

    /** How many days' dates are spelled out for Claude, so it never works out a weekday itself. */
    private const CALENDAR_DAYS = 14;

    /** Words that say a visit was booked, moved or cancelled: only this class may say so. */
    private const CLAIMS = '/ჩაგწერე|ჩაწერილი\s+ხართ|ჩაწერილია|ჩაგინიშნე|(?:დაგი|და|დაგვი)ჯავშნ(?:ილია|ეთ|ე(?!\p{L}))|დადასტურებულია|გადავიტანე|გადატანილია|გავაუქმე|გაუქმებულია'
        .'|\b(?:you(?:’|\'| a)re (?:now )?(?:booked|all set|confirmed)|(?:i|we)(?:’ve|\'ve| have)? (?:booked|cancell?ed|moved|rescheduled)|(?:appointment|visit|booking) (?:is|has been) (?:now )?(?:booked|confirmed|cancell?ed|moved|rescheduled))\b'
        .'|записал[аи]? вас|вас записал|вы записаны|забронировал|запись подтвержден|отменили|перенесли/iu';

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
        return $this->bookableDoctors()->map(function (Doctor $doctor) use ($shop): string {
            $facts = array_filter([
                filled($doctor->specialty) ? "specialty: {$doctor->specialty}" : null,
                $this->languagesOf($doctor) !== '' ? 'speaks: '.$this->languagesOf($doctor) : null,
                $doctor->experience_years !== null ? "{$doctor->experience_years} years of experience" : null,
                filled($doctor->bio) ? 'about: '.mb_strimwidth(trim((string) preg_replace('/\s+/u', ' ', (string) $doctor->bio)), 0, self::BIO_LENGTH, '…') : null,
            ]);
            $services = $doctor->services->where('is_active', true)->map(function (Service $service) use ($doctor, $shop): string {
                $price = $doctor->priceFor($service);
                $text = $price === null
                    ? 'price on request'
                    : ($service->price_from ? 'from ' : '').Money::format($price, 'en', $shop->currency());

                return "{$service->name} ({$text}, {$doctor->durationFor($service)} min".($doctor->noteFor($service) !== null ? '; '.$doctor->noteFor($service) : '').')';
            })->implode(', ');

            return '- '.$doctor->name.($facts === [] ? '' : ' ('.implode('; ', $facts).')').': '.$services;
        })->implode("\n");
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

        return "Patients can book up to {$last}. Dates: {$calendar}.\n"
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
        $type = $this->field($action, 'type');
        $number = is_int($action['visit'] ?? null) ? $action['visit'] : 0;
        $visit = $number > 0 ? $this->visits($conversation)->values()->get($number - 1) : null;
        $date = $this->date($this->field($action, 'date'));
        $time = $this->time($this->field($action, 'time'));

        if ($type === 'cancel') {
            return $this->cancel($visit, $date, $time, $shop, $locale);
        }

        if ($type === 'move' && $visit === null) {
            return $this->retry('Nothing was moved: that number is not one of the visits booked from this chat. If they mean a visit that is not listed, say the team will help with it.', $this->say('not_found', $locale));
        }

        // A visit being moved keeps its service.
        $service = $visit?->service_id !== null && $type !== 'book'
            ? Service::query()->find($visit->service_id)
            : $this->named(Service::query()->where('is_active', true)->get()->toBase(), $this->field($action, 'service'));

        if (! $service instanceof Service) {
            return $this->retry('Nothing was done: no service has that name. Ask which service they want, using the names in the list.', $this->say('which_service', $locale));
        }

        if (! $this->bookableDoctors()->contains(fn (Doctor $doctor): bool => $doctor->offers($service))) {
            return $this->toTeam($this->say('team_books', $locale));
        }

        $wanted = $this->field($action, 'doctor');
        $doctor = $wanted === '' ? null : $this->named($this->bookableDoctors(), $wanted);

        if ($wanted !== '' && (! $doctor instanceof Doctor || ! $doctor->offers($service))) {
            return $this->offer($shop, $service, null, $date, $time, $visit, $locale, "No doctor called \"{$wanted}\" takes bookings for this service; say so and offer these times with the doctors who do.");
        }

        $outcome = match ($type) {
            'book' => $this->book($action, $conversation, $shop, $service, $doctor, $date, $time, $locale),
            'move' => $this->move($visit, $conversation, $shop, $service, $doctor, $date, $time, $locale),
            default => $this->offer($shop, $service, $doctor, $date, $time, $visit, $locale),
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
     * @return Outcome
     */
    private function book(array $action, ChatConversation $conversation, Shop $shop, Service $service, ?Doctor $doctor, ?string $date, ?string $time, string $locale): array
    {
        if ($date === null || $time === null) {
            return $this->offer($shop, $service, $doctor, $date, $time, null, $locale);
        }

        [$doctor, $refusal] = $this->chosen($conversation, $shop, $service, $doctor, $date, $time, null, $locale);

        if ($refusal !== null) {
            return $refusal;
        }

        $name = mb_substr($this->field($action, 'name'), 0, 120);
        $phone = PhoneNormalizer::normalizeMobile($this->field($action, 'phone'));

        if ($name === '' || $phone === null) {
            return $this->done($this->say('need_contact', $locale));
        }

        $start = ClinicTime::at($shop, $date, $time);
        // A retried job, or a second "yes": the visit is already there, so it is only confirmed again.
        $existing = fn (): ?Appointment => $this->visits($conversation)->first(fn (Appointment $visit): bool => $visit->service_id === $service->id && $visit->starts_at->equalTo($start));

        if (($booked = $existing()) !== null) {
            return $this->done($this->confirmation('booked', $booked, $shop, $locale));
        }

        // Counted per chat too: giving another phone number does not allow more visits.
        if ($this->visits($conversation)->count() >= BookingRules::for($shop)->maxUpcoming) {
            return $this->toTeam('');
        }

        $book = fn (?int $doctorId): Appointment => $this->appointments->book([
            'doctor_id' => $doctorId,
            'service_id' => $service->id,
            'starts_at' => $start,
            'patient_name' => $name,
            'patient_phone' => $phone,
            'chat_conversation_id' => $conversation->id,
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
            return $this->toTeam($this->say('too_late', $locale));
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
            return $this->toTeam($this->say('too_late', $locale));
        }

        return $this->done($this->confirmation('cancelled', $visit, $shop, $locale));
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
     * @return array{0: Doctor|null, 1: Outcome|null}
     */
    private function chosen(ChatConversation $conversation, Shop $shop, Service $service, ?Doctor $doctor, string $date, string $time, ?Appointment $visit, string $locale): array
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

        return [$doctor, $this->offer($shop, $service, $doctor, $date, $time, $visit, $locale, "Nothing was booked or changed for {$date} {$time}: the patient has not chosen that exact time themselves (a \"yes\", or only their name and number, does not choose one of several times). Offer these times, ask which one they want, and keep the name and number they gave.")];
    }

    /**
     * @return Outcome
     */
    private function refused(BookingRefused $refusal, Shop $shop, Service $service, ?Doctor $doctor, string $date, string $time, ?Appointment $visit, string $locale): array
    {
        $rules = BookingRules::for($shop);

        // Too many or overlapping visits are handed over without a word: whose visits those are is not this chat's business.
        if (in_array($refusal->reason, ['too_many', 'patient_busy', 'booking_off'], true)) {
            return $this->toTeam('');
        }

        if ($refusal->reason === 'too_late') {
            return $this->toTeam($this->say('too_late', $locale));
        }

        $why = match ($refusal->reason) {
            'too_soon' => "that is too soon: a visit needs at least {$rules->minNoticeMinutes} minutes' notice",
            'too_far' => 'that date is further ahead than patients can book (until '.ClinicTime::addDays(ClinicTime::today($shop), $rules->daysAhead).')',
            'clinic_closed' => 'the clinic is closed then',
            'doctor_off' => 'the doctor is away then',
            'day_full' => 'that doctor has no room left that day',
            default => 'that time is not free',
        };

        return $this->offer($shop, $service, $doctor, $date, $time, $visit, $locale, "Nothing was booked or changed for {$date} {$time}: {$why}. Say so in a few words and offer other times.");
    }

    /**
     * The free times for Claude to offer: on the asked date, else on the next days that have any.
     *
     * @return Outcome
     */
    private function offer(Shop $shop, Service $service, ?Doctor $doctor, ?string $date, ?string $time, ?Appointment $visit, string $locale, ?string $why = null): array
    {
        $today = ClinicTime::today($shop);
        $last = ClinicTime::addDays($today, BookingRules::for($shop)->daysAhead);

        if ($date !== null && $date > $last) {
            $why ??= "The date they asked for ({$date}) is further ahead than patients can book (until {$last}). Say so.";
        }

        $from = $date !== null && $date >= $today && $date <= $last ? $date : $today;
        $days = $this->freeDays($shop, $service, $doctor, $from, $last, $date, $visit?->id);

        // Nothing from the asked date on: anything sooner is still worth offering.
        if ($days === [] && $from !== $today) {
            $days = $this->freeDays($shop, $service, $doctor, $today, $last, null, $visit?->id);
        }

        // That doctor has nothing: the others might.
        if ($days === [] && $doctor !== null) {
            $days = $this->freeDays($shop, $service, null, $today, $last, null, $visit?->id);
            $why ??= "{$doctor->name} has no free time; these are other doctors.";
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
            foreach ($this->pick($slots, $shop, $time, $limit) as $slot) {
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

        $feedback = ($why !== null ? $why."\n" : '').$asked
            ."Free times for {$service->name} (only these are free; use the day names as written):\n".implode("\n", $lines)."\n"
            .($exact instanceof Slot
                ? 'Now answer the patient: the time they asked for is free. Say so, with the doctor, and ask only whether to book it (do not offer any other time)'
                : 'Now answer the patient: offer 2 or 3 of these times with the doctor (or say the one they asked for is free) and ask which suits them')
            .($visit === null ? ', and for their name and mobile number if they have not given them' : '')
            .'. Nothing is booked yet: never say it is.';

        // The time the patient named may be repeated back to them ("12:00 is taken").
        return ['reply' => $this->say('free', $locale, ['times' => implode('; ', $plain)]), 'handoff' => null, 'feedback' => $feedback, 'times' => array_values(array_unique($time !== null ? [...$free, $time] : $free)), 'options' => $options];
    }

    /**
     * Free slots, one per starting time, for the first two days that have any: the asked date alone when it has some.
     *
     * @return array<string, list<Slot>>
     */
    private function freeDays(Shop $shop, Service $service, ?Doctor $doctor, string $from, string $to, ?string $asked, ?int $ignoreId): array
    {
        $schedule = ClinicSchedule::load($shop, $from, $to);

        if ($ignoreId !== null) {
            $schedule->forget($ignoreId);
        }

        $days = [];

        foreach (ClinicTime::dates($from, $to) as $date) {
            $slots = $this->daySlots($schedule, $service, $doctor?->id, $date);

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
     * @return Collection<int, Slot>
     */
    private function daySlots(ClinicSchedule $schedule, Service $service, ?int $doctorId, string $date): Collection
    {
        return $schedule->doctors()
            ->toBase()
            ->filter(fn (Doctor $doctor): bool => $doctorId === null || $doctor->id === $doctorId)
            ->values()
            ->flatMap(fn (Doctor $doctor): array => $this->slots->slots($schedule, $service, $doctor, $date, BookingAudience::Patient))
            ->sortBy(fn (Slot $slot): array => [$slot->start->getTimestamp(), $slot->doctorId])
            ->values();
    }

    private function freeAt(Shop $shop, Service $service, CarbonImmutable $start, ?int $doctorId = null, ?int $ignoreId = null): ?Slot
    {
        $date = ClinicTime::date($shop, $start);
        $schedule = ClinicSchedule::load($shop, $date, $date);

        if ($ignoreId !== null) {
            $schedule->forget($ignoreId);
        }

        return $this->daySlots($schedule, $service, $doctorId, $date)->first(fn (Slot $slot): bool => $slot->start->equalTo($start));
    }

    /**
     * A few of a day's times: those nearest the asked time, else spread over the day.
     *
     * @param  list<Slot>  $slots
     * @return list<Slot>
     */
    private function pick(array $slots, Shop $shop, ?string $time, int $limit): array
    {
        if (count($slots) <= $limit) {
            return $slots;
        }

        if ($time !== null) {
            return collect($slots)
                ->sortBy(fn (Slot $slot): int => abs($slot->start->getTimestamp() - ClinicTime::at($shop, ClinicTime::date($shop, $slot->start), $time)->getTimestamp()))
                ->take($limit)
                ->sortBy(fn (Slot $slot): int => $slot->start->getTimestamp())
                ->values()
                ->all();
        }

        return array_map(fn (int $index): Slot => $slots[(int) round($index * (count($slots) - 1) / ($limit - 1))], range(0, $limit - 1));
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
        return CarbonImmutable::parse($date, 'UTC')->locale($locale)->translatedFormat('l, j F');
    }

    private function confirmation(string $what, Appointment $appointment, Shop $shop, string $locale): string
    {
        $at = ClinicTime::local($shop, $appointment->starts_at);
        $kind = $what !== 'cancelled' && $appointment->status === AppointmentStatus::Pending ? 'pending' : $what;
        $reply = $this->say($kind, $locale, [
            'service' => (string) $appointment->service_name,
            'doctor' => (string) Doctor::query()->find($appointment->doctor_id)?->name,
            'date' => $this->day($at->toDateString(), $locale),
            'time' => $at->format('H:i'),
        ]);

        return $what !== 'cancelled' && filled($shop->address) ? $reply.' '.$this->say('address', $locale, ['address' => rtrim($shop->address, '.')]) : $reply;
    }

    /**
     * The app's own words, in the patient's language (ka, en or ru).
     *
     * @param  array<string, string>  $values
     */
    private function say(string $what, string $locale, array $values = []): string
    {
        [$english, $russian] = match ($what) {
            'booked' => ['You are booked: :service with :doctor, :date at :time.', 'Вы записаны: :service, врач :doctor, :date в :time.'],
            'pending' => ['I have noted your visit: :service with :doctor, :date at :time. The clinic will confirm it.', 'Мы отметили ваш визит: :service, врач :doctor, :date в :time. Клиника его подтвердит.'],
            'moved' => ['Your visit is moved: :service with :doctor, :date at :time.', 'Ваш визит перенесён: :service, врач :doctor, :date в :time.'],
            'cancelled' => ['Your visit is cancelled: :service, :date at :time.', 'Ваш визит отменён: :service, :date в :time.'],
            'address' => ['Address: :address.', 'Адрес: :address.'],
            'need_contact' => ['To book the visit, please write your name and mobile number.', 'Чтобы записать вас, напишите, пожалуйста, имя и номер мобильного.'],
            'free' => ['Free times: :times. Which one suits you?', 'Свободное время: :times. Какое вам подходит?'],
            'no_times' => ['I am sorry, there is no free time for this in the coming days.', 'К сожалению, в ближайшие дни свободного времени на это нет.'],
            'team_books' => ['The team books this service: please write the day and time that suit you.', 'На эту услугу записывает администратор: напишите удобные день и время.'],
            'which_service' => ['Which service would you like to book?', 'На какую услугу вас записать?'],
            'not_found' => ['I cannot find that visit in this chat. Which visit do you mean?', 'Я не нахожу такой визит в этом чате. Какой визит вы имеете в виду?'],
            'too_late' => ['It is too close to the visit to change it here.', 'До визита осталось слишком мало времени, чтобы изменить его здесь.'],
            default => ['Your visit is not booked yet. Please write the day and time you want, your name and mobile number.', 'Вы ещё не записаны. Напишите, пожалуйста, удобные день и время, имя и номер мобильного.'],
        };

        return $locale === 'ru'
            ? strtr($russian, collect($values)->mapWithKeys(fn (string $value, string $key): array => [':'.$key => $value])->all())
            : __($english, $values, $locale);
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
    private function toTeam(string $reply): array
    {
        return ['reply' => $reply, 'handoff' => HandoffReason::Requested, 'feedback' => null, 'times' => []];
    }

    /**
     * @return Outcome
     */
    private function retry(string $feedback, string $fallback): array
    {
        return ['reply' => $fallback, 'handoff' => null, 'feedback' => $feedback, 'times' => []];
    }
}
