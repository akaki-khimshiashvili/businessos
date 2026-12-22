<?php

namespace App\Services\Booking;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Shop;
use App\Models\SlotHold;
use App\Models\TimeOff;
use App\Support\BookingRules;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * The current clinic's doctors, hours, time off and taken times for a range of dates, loaded once and then read in
 * memory. Planned changes can be noted on it (book, forget) without saving anything.
 */
class ClinicSchedule
{
    /** @var array<int, array<string, array<int|string, array{start: CarbonImmutable, end: CarbonImmutable}>>> doctor → date → visit */
    private array $visits = [];

    private int $planned = 0;

    /** @var array<int, list<array{id: int, start: CarbonImmutable, end: CarbonImmutable, userId: int, by: string, ref: string, label: string|null, until: CarbonImmutable, appointmentId: int|null}>> doctor → holds placed by the team */
    private array $holds = [];

    /** Whose holds do not count against them: the signed-in person's own. The website and the chat assistant have no one. */
    private ?int $viewer = null;

    /**
     * @param  Collection<int, Doctor>  $doctors  Keyed by id
     * @param  Collection<int, TimeOff>  $timeOff
     */
    private function __construct(
        public readonly Shop $shop,
        public readonly BookingRules $rules,
        private readonly Collection $doctors,
        private readonly Collection $timeOff,
    ) {}

    public static function load(Shop $shop, string $from, string $to): self
    {
        $start = ClinicTime::at($shop, $from);
        $end = ClinicTime::at($shop, ClinicTime::addDays($to, 1));

        $doctors = Doctor::query()
            ->with([
                'services',
                'hours',
                'dateHours' => fn ($query) => $query->whereBetween('date', [$from, $to]),
            ])
            ->orderBy('position')->orderBy('id')
            ->get()
            ->keyBy('id');

        $schedule = new self(
            $shop,
            BookingRules::for($shop),
            $doctors,
            TimeOff::query()->where('starts_at', '<', $end)->where('ends_at', '>', $start)->orderBy('starts_at')->get(),
        );

        Appointment::query()
            ->whereIn('status', AppointmentStatus::active())
            ->holdingTime()
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->get(['id', 'doctor_id', 'starts_at', 'ends_at'])
            ->each(fn (Appointment $visit) => $schedule->book($visit->doctor_id, CarbonImmutable::instance($visit->starts_at), CarbonImmutable::instance($visit->ends_at), $visit->id));

        $schedule->viewer = auth()->id();

        SlotHold::query()->active()->with('user:id,name')
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->get()
            ->each(function (SlotHold $hold) use ($schedule): void {
                $schedule->holds[$hold->doctor_id][] = [
                    'id' => $hold->id,
                    'start' => CarbonImmutable::instance($hold->starts_at),
                    'end' => CarbonImmutable::instance($hold->ends_at),
                    'userId' => $hold->user_id,
                    'by' => (string) $hold->user?->name,
                    'ref' => $hold->ref,
                    'label' => $hold->label,
                    'until' => CarbonImmutable::instance($hold->expires_at),
                    'appointmentId' => $hold->appointment_id,
                ];
            });

        return $schedule;
    }

    /**
     * In the clinic's list order.
     *
     * @return Collection<int, Doctor>
     */
    public function doctors(): Collection
    {
        return $this->doctors;
    }

    /**
     * The same schedule (taken times included) for only the doctors the callback keeps.
     *
     * @param  callable(Doctor): bool  $keep
     */
    public function onlyDoctors(callable $keep): self
    {
        $copy = new self($this->shop, $this->rules, $this->doctors->filter($keep), $this->timeOff);
        $copy->visits = $this->visits;
        $copy->planned = $this->planned;
        $copy->holds = $this->holds;
        $copy->viewer = $this->viewer;

        return $copy;
    }

    public function doctor(int $id): ?Doctor
    {
        return $this->doctors->get($id);
    }

    /**
     * When the doctor works on the date: that date's own hours if any, else their weekly hours, else (a doctor who follows
     * the clinic and has no weekly hours of their own) the clinic's.
     *
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public function shifts(Doctor $doctor, string $date): array
    {
        $weekday = CarbonImmutable::parse($date, 'UTC')->dayOfWeekIso;
        $oneOff = $doctor->dateHours->filter(fn ($row): bool => $row->date->toDateString() === $date);

        $rows = match (true) {
            $oneOff->isNotEmpty() => $oneOff->map(fn ($row): array => [$row->starts_at, $row->ends_at])->values()->all(),
            // Their own week (an empty one is a doctor who works no days), unless they follow the clinic and have none.
            $doctor->hours->isNotEmpty() || ! $doctor->uses_clinic_hours => $doctor->hours->where('weekday', $weekday)->map(fn ($row): array => [$row->starts_at, $row->ends_at])->values()->all(),
            default => array_values(array_map(
                fn (array $row): array => [$row['start'], $row['end']],
                array_filter($this->rules->hours, fn (array $row): bool => $row['weekday'] === $weekday),
            )),
        };

        usort($rows, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return array_map(fn (array $row): array => [ClinicTime::at($this->shop, $date, $row[0]), ClinicTime::at($this->shop, $date, $row[1])], $rows);
    }

    /**
     * The interval patients can start a visit at with this doctor: their own, else the clinic's.
     */
    public function slotStep(Doctor $doctor): int
    {
        $own = $doctor->slot_step_minutes;

        return $own !== null && in_array($own, BookingRules::SLOT_STEPS, true) ? $own : $this->rules->slotStep;
    }

    /**
     * Rest after a visit with this doctor.
     */
    public function buffer(Doctor $doctor): int
    {
        return $doctor->buffer_minutes ?? $this->rules->buffer;
    }

    public function minNotice(Doctor $doctor): int
    {
        return $doctor->min_notice_minutes ?? $this->rules->minNoticeMinutes;
    }

    /**
     * How many days ahead patients can book this doctor: their own, never further than the clinic allows.
     */
    public function daysAhead(Doctor $doctor): int
    {
        return $doctor->days_ahead === null ? $this->rules->daysAhead : min($doctor->days_ahead, $this->rules->daysAhead);
    }

    /**
     * The clinic's and doctors' time off touching the range.
     *
     * @return Collection<int, TimeOff>
     */
    public function timeOffBetween(CarbonImmutable $start, CarbonImmutable $end): Collection
    {
        return $this->timeOff->filter(fn (TimeOff $off): bool => $off->starts_at->lt($end) && $off->ends_at->gt($start))->values();
    }

    public function clinicClosed(CarbonImmutable $start, CarbonImmutable $end): bool
    {
        return $this->timeOff->contains(fn (TimeOff $off): bool => $off->doctor_id === null && $off->starts_at->lt($end) && $off->ends_at->gt($start));
    }

    public function doctorAway(int $doctorId, CarbonImmutable $start, CarbonImmutable $end): bool
    {
        return $this->timeOff->contains(fn (TimeOff $off): bool => $off->doctor_id === $doctorId && $off->starts_at->lt($end) && $off->ends_at->gt($start));
    }

    /**
     * The doctor's taken times on the date.
     *
     * @return array<int|string, array{start: CarbonImmutable, end: CarbonImmutable}>
     */
    public function visits(int $doctorId, string $date): array
    {
        return $this->visits[$doctorId][$date] ?? [];
    }

    /**
     * Another person's hold on the doctor's time that overlaps these minutes, if any. For patients (the website, the chat) every
     * hold counts, even those of a team member who happens to be signed in on the same browser.
     *
     * @return array{id: int, start: CarbonImmutable, end: CarbonImmutable, userId: int, by: string, ref: string, label: string|null, until: CarbonImmutable, appointmentId: int|null}|null
     */
    public function heldByOther(int $doctorId, CarbonImmutable $start, CarbonImmutable $end, bool $ownCounts = false): ?array
    {
        foreach ($this->holds[$doctorId] ?? [] as $hold) {
            if (($ownCounts || $hold['userId'] !== $this->viewer) && $start->lt($hold['end']) && $hold['start']->lt($end)) {
                return $hold;
            }
        }

        return null;
    }

    /**
     * Every hold loaded, for drawing on the calendar.
     *
     * @return list<array{id: int, doctorId: int, start: CarbonImmutable, end: CarbonImmutable, userId: int, by: string, ref: string, mine: bool}>
     */
    public function holds(): array
    {
        $all = [];

        foreach ($this->holds as $doctorId => $holds) {
            foreach ($holds as $hold) {
                $all[] = [...$hold, 'doctorId' => $doctorId, 'mine' => $hold['userId'] === $this->viewer];
            }
        }

        return $all;
    }

    public function book(int $doctorId, CarbonImmutable $start, CarbonImmutable $end, ?int $appointmentId = null): void
    {
        $this->visits[$doctorId][ClinicTime::date($this->shop, $start)][$appointmentId ?? 'planned-'.++$this->planned] = ['start' => $start, 'end' => $end];
    }

    public function forget(int $appointmentId): void
    {
        foreach ($this->visits as $doctorId => $dates) {
            foreach (array_keys($dates) as $date) {
                unset($this->visits[$doctorId][$date][$appointmentId]);
            }
        }
    }
}
