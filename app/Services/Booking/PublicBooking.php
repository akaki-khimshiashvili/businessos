<?php

namespace App\Services\Booking;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\BookingAudience;
use App\Exceptions\BookingRefused;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Scopes\VerifiedBookingScope;
use App\Models\Service;
use App\Models\Shop;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Sms\AppointmentSms;
use App\Support\AtomicLimit;
use App\Support\BookingRules;
use App\Support\SmsNumber;
use App\Support\Terms;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * What the clinic's public booking page does: what it shows, which times are free, and booking, cancelling and moving a
 * visit with the link the patient was given. Everything runs as the clinic (CurrentShop) and goes through
 * AppointmentService with the patient audience, so the rules are the ones the AI assistant keeps too.
 */
class PublicBooking
{
    /** A visit's link stops working this many days after the visit. */
    public const LINK_DAYS = 30;

    public const MAX_RANGE_DAYS = 31;

    /** Bookings one phone number may make a day. */
    public const PER_PHONE_PER_DAY = 3;

    public function __construct(
        private AppointmentService $appointments,
        private SlotFinder $slots,
        private ClinicNotifier $notifier,
        private AppointmentSms $sms,
    ) {}

    /**
     * The secret in a visit's link. Made from the booking's idempotency key, so a repeated submit gets the same link and
     * the clinic's emails can carry it, while only its hash is stored.
     */
    public static function tokenFor(int $shopId, string $idempotencyKey): string
    {
        return substr(hash_hmac('sha256', 'visit|'.$shopId.'|'.$idempotencyKey, (string) config('app.key')), 0, 40);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The visit a link belongs to in the current clinic, or null (unknown, malformed or expired).
     */
    public function findByToken(string $token): ?Appointment
    {
        if (preg_match('/^[a-f0-9]{40}$/', $token) !== 1) {
            return null;
        }

        $hash = self::hash($token);
        $appointment = Appointment::query()->withoutGlobalScope(VerifiedBookingScope::class)->where('public_token_hash', $hash)->first();

        if ($appointment === null || ! hash_equals((string) $appointment->public_token_hash, $hash)) {
            return null;
        }

        return $appointment->ends_at->copy()->addDays(self::LINK_DAYS)->isPast() ? null : $appointment;
    }

    /**
     * The doctors the page shows, in the clinic's order, with their services loaded.
     *
     * @return Collection<int, Doctor>
     */
    public function doctors(): Collection
    {
        return Doctor::query()->with('services')->orderBy('position')->orderBy('id')->get()->filter(fn (Doctor $doctor): bool => $doctor->isPublic())->values();
    }

    /**
     * What the page lists: services with a bookable doctor, and those doctors with their own price, time and note.
     *
     * @return array{services: list<array<string, mixed>>, doctors: list<array<string, mixed>>}
     */
    public function catalog(Shop $shop): array
    {
        $doctors = $this->doctors();
        $services = [];

        $active = Service::query()->with('items')->where('is_active', true);

        // An appointments business shows its services in the owner's order; a clinic keeps them alphabetical.
        $list = $shop->isAppointments()
            ? Service::inOwnerOrder($active->orderBy('id')->get())
            : $active->orderByRaw('category is null')->orderBy('category')->orderBy('name')->get();

        foreach ($list as $service) {
            $offers = $doctors->filter(fn (Doctor $doctor): bool => $doctor->offers($service))->map(function (Doctor $doctor) use ($service): array {
                $own = $doctor->services->firstWhere('id', $service->id)?->pivot->price !== null;

                return [
                    'doctorId' => $doctor->id,
                    'price' => $doctor->priceFor($service),
                    'wasPrice' => $doctor->wasPriceFor($service),
                    'priceFrom' => (! $own || $service->isOnSale()) && $service->price_from,
                    'durationMinutes' => $doctor->durationFor($service),
                    'note' => $doctor->noteFor($service),
                ];
            })->values();

            if ($offers->isEmpty()) {
                continue;
            }

            $services[] = [
                'id' => $service->id,
                'name' => $service->name,
                'category' => $service->category,
                'description' => $service->description,
                // What a group is made of; empty for an ordinary service.
                'includes' => $service->includedNames(),
                'price' => $service->currentPrice(),
                'wasPrice' => $service->isOnSale() ? $service->price : null,
                'priceFrom' => $service->price_from,
                'durationMinutes' => $service->duration_minutes,
                'offers' => $offers->all(),
            ];
        }

        $shown = collect($services)->pluck('offers')->flatten(1)->pluck('doctorId')->unique();

        return [
            'services' => $services,
            'doctors' => $doctors->filter(fn (Doctor $doctor): bool => $shown->contains($doctor->id))->map(fn (Doctor $doctor): array => [
                'id' => $doctor->id,
                'name' => $doctor->name,
                'specialty' => $doctor->specialty,
                'bio' => $doctor->bio,
                'languages' => array_values($doctor->languages ?? []),
                'experienceYears' => $doctor->experience_years,
                'photoUrl' => $doctor->photo_path !== null ? route('book.photo', [$shop->booking_slug, $doctor->id]).'?v='.md5($doctor->photo_path) : null,
            ])->values()->all(),
        ];
    }

    /**
     * Free times for a service between two dates (clinic's clock): per date, one entry per starting time; with no doctor
     * chosen, the doctor the clinic would assign. The only source is SlotFinder with the patient audience.
     *
     * @return array{days: array<string, int>, slots: array<string, list<array{time: string, endTime: string, doctorId: int, doctorName: string}>>, next: string|null, today: string, lastDate: string, timezone: string}
     */
    public function availability(Shop $shop, Service $service, ?Doctor $doctor, string $from, string $to, ?Appointment $moving = null): array
    {
        $today = ClinicTime::today($shop);
        $schedule = $this->schedule($shop, $from, $to, $moving);
        [$days, $slots] = $this->free($schedule, $shop, $service, $doctor, $from, $to);
        $next = null;

        if (array_sum($days) === 0) {
            $next = $this->nextFreeDate($shop, $service, $doctor, ClinicTime::addDays($to, 1), $moving);
        }

        return [
            'days' => $days,
            'slots' => $slots,
            'next' => $next,
            'today' => $today,
            'lastDate' => ClinicTime::addDays($today, $schedule->rules->daysAhead),
            'timezone' => $shop->timezone(),
        ];
    }

    /**
     * The first free time for a service with each doctor who does it, and with anyone: what the page shows under each doctor
     * ("Next free: Tue 12:30"). Looks a month ahead (never further than patients may book); null where nothing is free.
     *
     * @return array{any: array{date: string, time: string, doctorName: string}|null, doctors: array<int, array{date: string, time: string}|null>}
     */
    public function nextFree(Shop $shop, Service $service): array
    {
        $today = ClinicTime::today($shop);
        $rules = BookingRules::for($shop);
        $to = ClinicTime::addDays($today, min($rules->daysAhead, self::MAX_RANGE_DAYS - 1));
        $schedule = $this->schedule($shop, $today, $to, null);
        $doctors = [];
        $any = null;

        foreach ($schedule->doctors()->filter(fn (Doctor $doctor): bool => $doctor->offers($service)) as $doctor) {
            $doctors[$doctor->id] = null;

            foreach (ClinicTime::dates($today, $to) as $date) {
                $first = $this->slots->slots($schedule, $service, $doctor, $date, BookingAudience::Patient)[0] ?? null;

                if ($first === null) {
                    continue;
                }

                $doctors[$doctor->id] = ['date' => $date, 'time' => ClinicTime::local($shop, $first->start)->format('H:i')];

                if ($any === null || $first->start->lt($any['start'])) {
                    $any = ['start' => $first->start, 'date' => $date, 'time' => $doctors[$doctor->id]['time'], 'doctorName' => $doctor->name];
                }

                break;
            }
        }

        return [
            'any' => $any === null ? null : ['date' => $any['date'], 'time' => $any['time'], 'doctorName' => $any['doctorName']],
            'doctors' => $doctors,
        ];
    }

    /**
     * Books the visit and returns it. A repeated submit with the same key gives the same visit back.
     *
     * @param  array{service_id: int, doctor_id?: int|null, date: string, time: string, name: string, phone: string, email?: string|null, note?: string|null, idempotency_key: string, locale: string}  $input
     *
     * @throws BookingRefused
     * @throws ValidationException
     */
    public function book(Shop $shop, array $input): Appointment
    {
        $phone = PhoneNormalizer::normalizeMobile($input['phone'], $shop->country);

        if ($phone === null) {
            throw ValidationException::withMessages(['phone' => __('Enter a Georgian mobile number, for example 555 12 34 56.')]);
        }

        $existing = Appointment::query()->withoutGlobalScope(VerifiedBookingScope::class)->where('idempotency_key', $input['idempotency_key'])->first();

        if ($existing !== null) {
            return $this->sameRequest($existing, $phone);
        }

        if (! BookingRules::for($shop)->enabled) {
            throw new BookingRefused('booking_off');
        }

        // Counted before the booking is made, so requests made at the same moment cannot all get through; given back below
        // when no booking comes of it.
        $limit = "book-phone:{$shop->id}:{$phone}";

        if (! AtomicLimit::take($limit, self::PER_PHONE_PER_DAY, 86400)) {
            throw new BookingRefused('phone_limit');
        }

        $shopLimit = "book-shop:{$shop->id}";
        $perHour = (int) config('businessos.booking.public_per_hour', 40);

        if (! AtomicLimit::take($shopLimit, $perHour, 3600)) {
            AtomicLimit::giveBack($limit, self::PER_PHONE_PER_DAY, 86400);

            throw new BookingRefused('shop_limit');
        }

        $booked = false;
        $codeTaken = false;

        try {
            $service = Service::query()->find($input['service_id']);

            if ($service === null || ! $service->is_active) {
                throw new BookingRefused('service_gone');
            }

            // Always on for a booking made online: it is not real until the code texted to the number is entered (unless
            // the platform cannot send texts at all, then it is made at once). Over a limit, it is refused.
            $code = null;

            if ($this->sms->canVerifyByText($phone)) {
                if (($refused = $this->sms->takeVerification($phone)) !== null) {
                    throw new BookingRefused($refused);
                }

                $codeTaken = true;
                $code = PhoneVerification::newCode();
            }

            // A Georgian business texts its codes to Georgian numbers only, so a foreign number cannot be checked: the
            // team confirms such a visit by hand, or anyone could fill the calendar with made-up numbers.
            $unverifiable = $shop->country === 'GE' && $this->sms->canSend() && SmsNumber::forGeorgia($phone) === null;

            try {
                $appointment = $this->appointments->book([
                    'doctor_id' => $input['doctor_id'] ?? null,
                    'service_id' => $service->id,
                    'starts_at' => ClinicTime::at($shop, $input['date'], $input['time']),
                    'patient_name' => $input['name'],
                    'patient_phone' => $phone,
                    'patient_email' => $input['email'] ?? null,
                    'patient_locale' => $input['locale'],
                    'note' => $input['note'] ?? null,
                    'public_token_hash' => self::hash(self::tokenFor($shop->id, $input['idempotency_key'])),
                    'idempotency_key' => $input['idempotency_key'],
                    'verification' => $code !== null ? ['code_hash' => $code['code_hash'], 'expires_at' => $code['expires_at']] : null,
                    'needs_confirmation' => $unverifiable,
                ], BookingAudience::Patient, AppointmentSource::Online);
            } catch (UniqueConstraintViolationException) {
                return $this->sameRequest(Appointment::query()->withoutGlobalScope(VerifiedBookingScope::class)->where('idempotency_key', $input['idempotency_key'])->firstOrFail(), $phone);
            }

            // Sent twice at once: the second waited its turn and got the first one's visit.
            if (! $appointment->wasRecentlyCreated) {
                return $this->sameRequest($appointment, $phone);
            }

            $booked = true;
        } finally {
            if (! $booked) {
                AtomicLimit::giveBack($limit, self::PER_PHONE_PER_DAY, 86400);
                AtomicLimit::giveBack($shopLimit, $perHour, 3600);

                if ($codeTaken) {
                    $this->sms->returnVerification($phone);
                }
            }
        }

        $this->forgetCached($shop);

        if ($code !== null && $appointment->isAwaitingVerification()) {
            $this->sms->verification($appointment, $code['code']);
        }

        return $appointment;
    }

    /**
     * Cancels the patient's visit; cancelling twice is fine.
     *
     * @throws BookingRefused
     */
    public function cancel(Shop $shop, Appointment $appointment): Appointment
    {
        if ($appointment->status === AppointmentStatus::Cancelled) {
            return $appointment;
        }

        $this->assertChangeable($appointment);
        $unannounced = $appointment->isAwaitingVerification();
        $this->appointments->cancel($appointment, BookingAudience::Patient, null, Terms::current()->t('Cancelled by the patient online'));

        if (! $unannounced) {
            $this->notifier->patientChanged($appointment, 'patient_cancelled');
        }

        $this->forgetCached($shop);

        return $appointment;
    }

    /**
     * Moves the visit to another time with the same doctor and service; asking for the time it already has is fine.
     * A clinic that confirms by hand is asked to confirm the new time.
     *
     * @throws BookingRefused
     */
    public function reschedule(Shop $shop, Appointment $appointment, CarbonImmutable $start): Appointment
    {
        $this->assertChangeable($appointment);

        if ($appointment->isAwaitingVerification()) {
            throw new BookingRefused('bad_status');
        }

        if ($appointment->starts_at->equalTo($start)) {
            return $appointment;
        }

        $doctor = Doctor::query()->with('services')->find($appointment->doctor_id);

        if ($doctor === null || ! $doctor->isPublic()) {
            throw new BookingRefused('not_bookable');
        }

        $appointment = $this->appointments->move($appointment, ['starts_at' => $start], BookingAudience::Patient);

        if ($appointment->status === AppointmentStatus::Confirmed && BookingRules::for($shop)->confirmation === 'manual') {
            $appointment->update(['status' => AppointmentStatus::Pending]);
        }

        $this->notifier->patientChanged($appointment, 'patient_moved');
        $this->forgetCached($shop);

        return $appointment;
    }

    /**
     * Whether the patient may still change the visit online (before the clinic's notice time).
     */
    public function mayChange(Shop $shop, Appointment $appointment): bool
    {
        return in_array($appointment->status, AppointmentStatus::upcoming(), true)
            && ! $appointment->isAwaitingVerification()
            && $appointment->starts_at->gte(now()->addHours(BookingRules::for($shop)->cancelNoticeHours));
    }

    /**
     * An .ics file for the visit.
     */
    public function invite(Shop $shop, Appointment $appointment): string
    {
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//BusinessOS//Booking//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:appointment-'.$appointment->id.'-'.$shop->id.'@'.parse_url((string) config('app.url'), PHP_URL_HOST),
            'DTSTAMP:'.now()->utc()->format('Ymd\THis\Z'),
            'DTSTART:'.$appointment->starts_at->copy()->utc()->format('Ymd\THis\Z'),
            'DTEND:'.$appointment->ends_at->copy()->utc()->format('Ymd\THis\Z'),
            'SUMMARY:'.$this->escape(trim(($appointment->service_name ?? __('Visit')).' – '.$shop->name)),
            'LOCATION:'.$this->escape(implode(', ', array_filter([$shop->name, $shop->address, $shop->city]))),
            'DESCRIPTION:'.$this->escape(implode("\n", array_filter([
                Doctor::query()->find($appointment->doctor_id)?->name,
                $shop->phone !== null ? __('Questions? Call :phone.', ['phone' => $shop->phone]) : null,
            ]))),
            'STATUS:'.($appointment->status === AppointmentStatus::Pending ? 'TENTATIVE' : ($appointment->status === AppointmentStatus::Cancelled ? 'CANCELLED' : 'CONFIRMED')),
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return implode("\r\n", array_map($this->fold(...), $lines))."\r\n";
    }

    /**
     * Bumps what the availability cache keys on, so a booking made here shows at once.
     */
    public function forgetCached(Shop $shop): void
    {
        Cache::add("book-version:{$shop->id}", 1, 86400);
        Cache::increment("book-version:{$shop->id}");
    }

    public function cacheVersion(Shop $shop): int
    {
        return (int) Cache::get("book-version:{$shop->id}", 1);
    }

    /**
     * @throws BookingRefused
     */
    private function assertChangeable(Appointment $appointment): void
    {
        if (! in_array($appointment->status, AppointmentStatus::upcoming(), true)) {
            throw new BookingRefused('bad_status');
        }
    }

    /**
     * A repeated submit: the same patient gets the same visit; someone else's key is refused.
     *
     * @throws ValidationException
     */
    private function sameRequest(Appointment $existing, string $phone): Appointment
    {
        if ($existing->patient_phone !== $phone) {
            throw ValidationException::withMessages(['idempotency_key' => __('This request was already used. Reload the page and try again.')]);
        }

        return $existing;
    }

    private function schedule(Shop $shop, string $from, string $to, ?Appointment $moving): ClinicSchedule
    {
        $schedule = ClinicSchedule::load($shop, $from, $to)->onlyDoctors(fn (Doctor $doctor): bool => $doctor->isPublic());

        if ($moving !== null) {
            $schedule->forget($moving->id);
        }

        return $schedule;
    }

    /**
     * @return array{0: array<string, int>, 1: array<string, list<array{time: string, endTime: string, doctorId: int, doctorName: string}>>}
     */
    private function free(ClinicSchedule $schedule, Shop $shop, Service $service, ?Doctor $doctor, string $from, string $to): array
    {
        $doctors = $doctor !== null
            ? collect([$schedule->doctor($doctor->id)])->filter()
            : $schedule->doctors()->filter(fn (Doctor $one): bool => $one->offers($service));
        $days = [];
        $slots = [];

        foreach (ClinicTime::dates($from, $to) as $date) {
            $byStart = [];

            foreach ($doctors as $one) {
                foreach ($this->slots->slots($schedule, $service, $one, $date, BookingAudience::Patient) as $slot) {
                    $byStart[$slot->start->getTimestamp()][] = $slot;
                }
            }

            ksort($byStart);
            $slots[$date] = [];

            foreach ($byStart as $candidates) {
                $pick = $candidates[0];

                if ($doctor === null && count($candidates) > 1) {
                    $assigned = $this->slots->assign($schedule, $service, $pick->start, BookingAudience::Patient);
                    $pick = collect($candidates)->first(fn (Slot $slot): bool => $slot->doctorId === $assigned?->id) ?? $pick;
                }

                $slots[$date][] = [
                    'time' => ClinicTime::local($shop, $pick->start)->format('H:i'),
                    'endTime' => ClinicTime::local($shop, $pick->end)->format('H:i'),
                    'doctorId' => $pick->doctorId,
                    'doctorName' => (string) $schedule->doctor($pick->doctorId)?->name,
                ];
            }

            $days[$date] = count($slots[$date]);
        }

        return [$days, $slots];
    }

    /**
     * The first date from the one given with a free time, looking as far ahead as patients may book.
     */
    private function nextFreeDate(Shop $shop, Service $service, ?Doctor $doctor, string $from, ?Appointment $moving): ?string
    {
        $last = ClinicTime::addDays(ClinicTime::today($shop), BookingRules::for($shop)->daysAhead);

        while ($from <= $last) {
            $to = min($last, ClinicTime::addDays($from, self::MAX_RANGE_DAYS - 1));
            [$days] = $this->free($this->schedule($shop, $from, $to, $moving), $shop, $service, $doctor, $from, $to);

            foreach ($days as $date => $count) {
                if ($count > 0) {
                    return $date;
                }
            }

            $from = ClinicTime::addDays($to, 1);
        }

        return null;
    }

    private function escape(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{2028}\x{2029}]/u', '', str_replace(["\r\n", "\r"], "\n", $text));

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\;', '\,', '\n'], $text);
    }

    /**
     * Lines of an .ics file are at most 75 bytes; longer ones continue on the next line after a space.
     */
    private function fold(string $line): string
    {
        $parts = [];

        while (strlen($line) > 75) {
            $cut = 75;

            while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
                $cut--;
            }

            $parts[] = substr($line, 0, $cut);
            $line = ' '.substr($line, $cut);
        }

        $parts[] = $line;

        return implode("\r\n", $parts);
    }
}
