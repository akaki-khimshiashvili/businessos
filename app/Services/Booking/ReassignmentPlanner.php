<?php

namespace App\Services\Booking;

use App\Enums\AppointmentStatus;
use App\Enums\BookingAudience;
use App\Exceptions\BookingRefused;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Service;
use App\Models\User;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What to do with appointments that can no longer happen as booked: the best free place (which needs the patient's yes
 * unless it is the very same time with another doctor), else call the patient. Earlier items of a plan count as taken.
 */
class ReassignmentPlanner
{
    /** How far ahead another time is looked for. */
    private const SEARCH_DAYS = 60;

    public function __construct(private CurrentShop $currentShop, private SlotFinder $slots, private AppointmentService $appointments) {}

    /**
     * Coming appointments flagged by ScheduleReview, optionally one doctor's.
     *
     * @return Collection<int, Appointment>
     */
    public function affected(?int $doctorId = null): Collection
    {
        return Appointment::query()
            ->with('service')
            ->whereNotNull('attention')
            ->whereIn('status', AppointmentStatus::upcoming())
            ->where('starts_at', '>=', now())
            ->when($doctorId !== null, fn ($query) => $query->where('doctor_id', $doctorId))
            ->orderBy('starts_at')
            ->get()
            ->toBase();
    }

    /**
     * @param  Collection<int, Appointment>  $appointments  With their service
     * @param  bool  $onlyBookable  Only doctors open to automatic bookings
     * @param  bool  $sameTimeOnly  Only "move": another doctor at the very same time, never another time
     * @return list<array{appointment: Appointment, action: string, doctorId: int|null, startsAt: CarbonImmutable|null, alternatives: list<Slot>}> action: move, reschedule or call
     */
    public function plan(Collection $appointments, bool $onlyBookable = false, bool $sameTimeOnly = false): array
    {
        if ($appointments->isEmpty()) {
            return [];
        }

        $shop = $this->currentShop->get()->refresh();
        $appointments = $appointments->sortBy('starts_at')->values();
        $today = ClinicTime::today($shop);
        $from = min($today, ClinicTime::date($shop, $appointments->first()->starts_at));
        $to = ClinicTime::addDays(max($today, ClinicTime::date($shop, $appointments->last()->starts_at)), self::SEARCH_DAYS);
        $schedule = ClinicSchedule::load($shop, $from, $to);
        $plan = [];

        foreach ($appointments as $appointment) {
            $service = $appointment->service;
            $start = CarbonImmutable::instance($appointment->starts_at);
            $item = ['appointment' => $appointment, 'action' => 'call', 'doctorId' => null, 'startsAt' => null, 'alternatives' => []];
            $end = CarbonImmutable::instance($appointment->ends_at);

            // Its own time is free to itself while a place is looked for; it is taken again below when nothing is found.
            $schedule->forget($appointment->id);

            if ($service !== null) {
                $doctors = $schedule->doctors()->filter(fn (Doctor $doctor): bool => $doctor->offers($service) && (! $onlyBookable || $doctor->accepts_bookings));

                if ($sameTimeOnly) {
                    $sameTime = $this->sameTime($schedule, $appointment, $doctors, $start);

                    if ($sameTime !== null) {
                        $item = [...$item, 'action' => 'move', 'doctorId' => $sameTime->id, 'startsAt' => $start];
                    }
                } elseif (($slot = $this->search($schedule, $appointment, $doctors, $today, null)) !== null) {
                    $item = [
                        ...$item,
                        'action' => $slot->doctorId !== $appointment->doctor_id && $slot->start->equalTo($start) ? 'move' : 'reschedule',
                        'doctorId' => $slot->doctorId,
                        'startsAt' => $slot->start,
                        'alternatives' => $this->alternatives($schedule, $appointment, $doctors, $today, $slot),
                    ];
                }
            }

            if ($item['action'] !== 'call') {
                $schedule->book($item['doctorId'], $item['startsAt'], $item['startsAt']->addMinutes($schedule->doctor($item['doctorId'])->durationFor($service)));
            } else {
                $schedule->book($appointment->doctor_id, $start, $end, $appointment->id);
            }

            $plan[] = $item;
        }

        return $plan;
    }

    /**
     * Carries out the chosen items, checking each again. A "move" keeps its time; a "reschedule" is here only because a
     * person picked that very appointment.
     *
     * @param  list<array{appointment_id: int, action: string, doctor_id?: int|null, starts_at?: CarbonImmutable|null}>  $items
     * @return array{applied: list<int>, failed: list<int>}
     */
    public function apply(array $items, ?User $actor = null): array
    {
        $result = ['applied' => [], 'failed' => []];

        foreach ($items as $item) {
            if (! in_array($item['action'], ['move', 'reschedule'], true)) {
                continue;
            }

            $appointment = Appointment::query()->find($item['appointment_id']);
            $changes = array_filter([
                'doctor_id' => $item['doctor_id'] ?? null,
                'starts_at' => $item['action'] === 'reschedule' ? ($item['starts_at'] ?? null) : null,
            ], fn (mixed $value): bool => $value !== null);

            try {
                if ($appointment === null || $changes === [] || ! in_array($appointment->status, AppointmentStatus::upcoming(), true)) {
                    throw new BookingRefused('not_movable');
                }

                $this->appointments->move($appointment, $changes, actor: $actor);
                $result['applied'][] = $appointment->id;
            } catch (BookingRefused) {
                $result['failed'][] = (int) $item['appointment_id'];
            }
        }

        return $result;
    }

    /**
     * The "auto_same_time" sick policy: a sick doctor's visits go to another free doctor at the same time. Times never
     * change by themselves.
     *
     * @return int How many moved
     */
    public function moveSameTime(int $doctorId, ?User $actor = null): int
    {
        $items = collect($this->plan($this->affected($doctorId), onlyBookable: true, sameTimeOnly: true))
            ->where('action', 'move')
            ->map(fn (array $item): array => ['appointment_id' => $item['appointment']->id, 'action' => 'move', 'doctor_id' => $item['doctorId']])
            ->values()->all();

        return count($this->apply($items, $actor)['applied']);
    }

    /**
     * Another free doctor at the very same time, the clinic's choice among them.
     *
     * @param  Collection<int, Doctor>  $doctors
     */
    private function sameTime(ClinicSchedule $schedule, Appointment $appointment, Collection $doctors, CarbonImmutable $start): ?Doctor
    {
        return $doctors
            ->filter(fn (Doctor $doctor): bool => $doctor->id !== $appointment->doctor_id
                && $this->slots->problem($schedule, $doctor, $appointment->service, $start, $doctor->durationFor($appointment->service), BookingAudience::Staff, $appointment->id) === null)
            ->sortBy(fn (Doctor $doctor): array => [! $doctor->accepts_bookings, count($schedule->visits($doctor->id, ClinicTime::date($schedule->shop, $start))), $doctor->position])
            ->first();
    }

    /**
     * The place to offer. The patient's own day comes first, then each later day; only when nothing is free from that day
     * on are the days before it looked at, nearest first. On a day: the doctor they had (the time closest to theirs), then
     * the others (the very same time first, then the closest).
     *
     * @param  Collection<int, Doctor>  $doctors
     * @param  bool|null  $sameDoctor  True: only the patient's own doctor; false: only the others; null: anyone
     */
    private function search(ClinicSchedule $schedule, Appointment $appointment, Collection $doctors, string $today, ?bool $sameDoctor): ?Slot
    {
        $shop = $schedule->shop;
        $notBefore = now()->addMinutes($schedule->rules->minNoticeMinutes);
        $start = CarbonImmutable::instance($appointment->starts_at);
        $original = ClinicTime::local($shop, $start);
        $first = max($today, $original->toDateString());
        $wanted = $original->hour * 60 + $original->minute;
        $dates = ClinicTime::dates($first, ClinicTime::addDays($first, self::SEARCH_DAYS));

        if ($first > $today) {
            array_push($dates, ...array_reverse(ClinicTime::dates($today, ClinicTime::addDays($first, -1))));
        }

        $doctors = $doctors->filter(fn (Doctor $doctor): bool => $sameDoctor === null || ($doctor->id === $appointment->doctor_id) === $sameDoctor);

        foreach ($dates as $date) {
            $slots = $doctors->flatMap(fn (Doctor $doctor): array => $this->slots->slots($schedule, $appointment->service, $doctor, $date, BookingAudience::Staff));

            // The patient's own time with another doctor counts even where it is off that doctor's usual grid.
            if ($date === $original->toDateString() && $start->gte($notBefore)) {
                $slots = $slots->merge($doctors
                    ->filter(fn (Doctor $doctor): bool => $this->slots->problem($schedule, $doctor, $appointment->service, $start, $doctor->durationFor($appointment->service), BookingAudience::Staff, $appointment->id) === null)
                    ->map(fn (Doctor $doctor): Slot => new Slot($doctor->id, $start, $start->addMinutes($doctor->durationFor($appointment->service)), false)));
            }

            $day = $slots
                ->filter(fn (Slot $slot): bool => $slot->start->gte($notBefore))
                ->unique(fn (Slot $slot): string => $slot->doctorId.'@'.$slot->start->getTimestamp())
                ->sortBy(function (Slot $slot) use ($appointment, $schedule, $shop, $wanted, $date): array {
                    $local = ClinicTime::local($shop, $slot->start);

                    return [
                        $slot->doctorId !== $appointment->doctor_id,
                        abs($local->hour * 60 + $local->minute - $wanted),
                        ! $slot->touching,
                        count($schedule->visits($slot->doctorId, $date)),
                        (int) $schedule->doctor($slot->doctorId)?->position,
                        $slot->start->getTimestamp(),
                    ];
                });

            if ($day->isNotEmpty()) {
                return $day->first();
            }
        }

        return null;
    }

    /**
     * What else to offer next to the chosen place: the best place with the patient's own doctor and the best with any
     * other doctor, when they are not the chosen one.
     *
     * @param  Collection<int, Doctor>  $doctors
     * @return list<Slot>
     */
    private function alternatives(ClinicSchedule $schedule, Appointment $appointment, Collection $doctors, string $today, Slot $chosen): array
    {
        return collect([true, false])
            ->map(fn (bool $sameDoctor): ?Slot => $this->search($schedule, $appointment, $doctors, $today, $sameDoctor))
            ->filter(fn (?Slot $slot): bool => $slot !== null && ! ($slot->doctorId === $chosen->doctorId && $slot->start->equalTo($chosen->start)))
            ->values()->all();
    }

    /**
     * Every free time for the appointment's service between two dates, for the person choosing a place by hand: the same
     * list as the public booking page, but for every doctor who does the service, and with the appointment's own time free.
     * With no doctor chosen, a time is shown once, with its own doctor if he is free then, else the one the clinic would assign.
     *
     * @return array{days: array<string, int>, slots: array<string, list<array{time: string, endTime: string, doctorId: int, doctorName: string}>>, next: string|null, today: string, lastDate: string, timezone: string}
     */
    public function availability(Appointment $appointment, ?int $doctorId, string $from, string $to): array
    {
        $shop = $this->currentShop->get();
        $today = ClinicTime::today($shop);
        $service = $appointment->service;
        $schedule = ClinicSchedule::load($shop, $from, $to);
        $schedule->forget($appointment->id);
        [$days, $slots] = $service === null ? [[], []] : $this->free($schedule, $service, $appointment, $doctorId, $from, $to);
        $last = ClinicTime::addDays($today, BookingRules::STAFF_DAYS_AHEAD);
        $next = null;

        if ($service !== null && array_sum($days) === 0) {
            for ($start = ClinicTime::addDays($to, 1); $start <= $last && $next === null; $start = ClinicTime::addDays($start, 31)) {
                $end = min($last, ClinicTime::addDays($start, 30));
                $window = ClinicSchedule::load($shop, $start, $end);
                $window->forget($appointment->id);
                $next = collect($this->free($window, $service, $appointment, $doctorId, $start, $end)[0])->filter(fn (int $count): bool => $count > 0)->keys()->first();
            }
        }

        return ['days' => $days, 'slots' => $slots, 'next' => $next, 'today' => $today, 'lastDate' => $last, 'timezone' => $shop->timezone()];
    }

    /**
     * The doctors who can take the appointment's service, for the list to choose from.
     *
     * @return list<array{id: int, name: string}>
     */
    public function doctorsFor(Appointment $appointment): array
    {
        $service = $appointment->service;

        if ($service === null) {
            return [];
        }

        return Doctor::query()->with('services')->where('is_active', true)->orderBy('position')->orderBy('id')->get()
            ->filter(fn (Doctor $doctor): bool => $doctor->offers($service))
            ->map(fn (Doctor $doctor): array => ['id' => $doctor->id, 'name' => $doctor->name])
            ->values()->all();
    }

    /**
     * @return array{0: array<string, int>, 1: array<string, list<array{time: string, endTime: string, doctorId: int, doctorName: string}>>}
     */
    private function free(ClinicSchedule $schedule, Service $service, Appointment $appointment, ?int $doctorId, string $from, string $to): array
    {
        $shop = $schedule->shop;
        $doctors = $schedule->doctors()->filter(fn (Doctor $doctor): bool => ($doctorId === null || $doctor->id === $doctorId) && $doctor->offers($service));
        $days = [];
        $slots = [];

        foreach (ClinicTime::dates($from, $to) as $date) {
            $byStart = [];

            foreach ($doctors as $doctor) {
                foreach ($this->slots->slots($schedule, $service, $doctor, $date, BookingAudience::Staff) as $slot) {
                    $byStart[$slot->start->getTimestamp()][] = $slot;
                }
            }

            ksort($byStart);
            $slots[$date] = [];

            foreach ($byStart as $candidates) {
                $pick = collect($candidates)->first(fn (Slot $slot): bool => $slot->doctorId === $appointment->doctor_id) ?? $candidates[0];

                if (count($candidates) > 1 && $pick->doctorId !== $appointment->doctor_id) {
                    $assigned = $this->slots->assign($schedule, $service, $pick->start, BookingAudience::Staff);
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
}
