<?php

namespace App\Services\Booking;

use App\Enums\BookingAudience;
use App\Models\Doctor;
use App\Models\Service;
use App\Models\Shop;
use App\Support\BookingRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The one place that says what is free: the calendar, booking, the reassignment plan and (later) the AI assistant all
 * ask here, so they never disagree.
 */
class SlotFinder
{
    /**
     * Every free slot for a service between two dates (clinic's clock), by time.
     *
     * @return Collection<int, Slot>
     */
    public function find(Shop $shop, Service $service, string $from, string $to, ?Doctor $doctor = null, BookingAudience $audience = BookingAudience::Staff): Collection
    {
        $schedule = ClinicSchedule::load($shop, $from, $to);
        $doctors = $doctor !== null ? collect([$schedule->doctor($doctor->id)])->filter() : $schedule->doctors()->values();

        return collect(ClinicTime::dates($from, $to))
            ->flatMap(fn (string $date) => $doctors->flatMap(fn (Doctor $one): array => $this->slots($schedule, $service, $one, $date, $audience)))
            ->sortBy(fn (Slot $slot): array => [$slot->start->getTimestamp(), $slot->doctorId])
            ->values();
    }

    /**
     * One doctor's free slots on one date: on the step grid from each shift's start, and right after each visit ends.
     *
     * @return list<Slot>
     */
    public function slots(ClinicSchedule $schedule, Service $service, Doctor $doctor, string $date, BookingAudience $audience): array
    {
        if (! $doctor->is_active || ! $doctor->offers($service)) {
            return [];
        }

        $minutes = $doctor->durationFor($service);
        $buffer = $schedule->buffer($doctor);
        $visits = $schedule->visits($doctor->id, $date);
        $slots = [];

        foreach ($schedule->shifts($doctor, $date) as [$opens, $closes]) {
            $starts = [];

            for ($start = $opens; $start->addMinutes($minutes)->lte($closes); $start = $start->addMinutes($schedule->slotStep($doctor))) {
                $starts[$start->getTimestamp()] = $start;
            }

            foreach ($visits as $visit) {
                $start = $visit['end']->addMinutes($buffer);

                if ($start->gte($opens) && $start->addMinutes($minutes)->lte($closes)) {
                    $starts[$start->getTimestamp()] = $start;
                }
            }

            ksort($starts);

            foreach ($starts as $start) {
                if ($this->problem($schedule, $doctor, $service, $start, $minutes, $audience) !== null) {
                    continue;
                }

                $end = $start->addMinutes($minutes);
                $touching = $start->equalTo($opens) || $end->equalTo($closes);

                foreach ($visits as $visit) {
                    $touching = $touching || $visit['end']->addMinutes($buffer)->equalTo($start) || $end->addMinutes($buffer)->equalTo($visit['start']);
                }

                $slots[] = new Slot($doctor->id, $start, $end, $touching);
            }
        }

        return $slots;
    }

    /**
     * Why this time cannot be booked (a BookingRefused reason), or null when it can. Reasons a "force" may override are
     * checked last, so they never hide one it may not.
     */
    public function problem(ClinicSchedule $schedule, Doctor $doctor, ?Service $service, CarbonImmutable $start, int $minutes, BookingAudience $audience, ?int $ignoreId = null): ?string
    {
        $rules = $schedule->rules;
        $shop = $schedule->shop;
        $end = $start->addMinutes($minutes);
        $date = ClinicTime::date($shop, $start);
        $today = ClinicTime::today($shop);

        if (! $doctor->is_active) {
            return 'doctor_inactive';
        }

        if ($service !== null && ! $doctor->offers($service)) {
            return 'service_not_offered';
        }

        if ($audience === BookingAudience::Patient) {
            if (! $rules->enabled) {
                return 'booking_off';
            }

            if (! $doctor->accepts_bookings) {
                return 'not_bookable';
            }

            if ($service !== null && ! $service->is_active) {
                return 'service_inactive';
            }

            if ($date > ClinicTime::addDays($today, $schedule->daysAhead($doctor))) {
                return 'too_far';
            }

            if ($start->lt(now()->addMinutes($schedule->minNotice($doctor)))) {
                return 'too_soon';
            }
        } else {
            if ($end->lte(now())) {
                return 'past';
            }

            if ($date > ClinicTime::addDays($today, BookingRules::STAFF_DAYS_AHEAD)) {
                return 'too_far';
            }
        }

        if ($schedule->clinicClosed($start, $end)) {
            return 'clinic_closed';
        }

        if ($schedule->doctorAway($doctor->id, $start, $end)) {
            return 'doctor_off';
        }

        if (! $this->insideHours($schedule, $doctor, $start, $end)) {
            return 'outside_hours';
        }

        $buffer = $schedule->buffer($doctor);
        $visits = $schedule->visits($doctor->id, $date);
        unset($visits[$ignoreId ?? 0]);

        foreach ($visits as $visit) {
            if ($start->lt($visit['end']->addMinutes($buffer)) && $visit['start']->lt($end->addMinutes($buffer))) {
                return 'taken';
            }
        }

        if ($schedule->heldByOther($doctor->id, $start, $end, $audience !== BookingAudience::Staff) !== null) {
            return 'held';
        }

        if ($doctor->daily_limit !== null && count($visits) >= $doctor->daily_limit) {
            return 'day_full';
        }

        return null;
    }

    public function insideHours(ClinicSchedule $schedule, Doctor $doctor, CarbonImmutable $start, CarbonImmutable $end): bool
    {
        foreach ($schedule->shifts($doctor, ClinicTime::date($schedule->shop, $start)) as [$opens, $closes]) {
            if ($start->gte($opens) && $end->lte($closes)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The times to offer first: the earliest days, there the ones leaving no gap, then by the clinic's assignment rule.
     * One per starting time.
     *
     * @return list<Slot>
     */
    public function best(ClinicSchedule $schedule, Service $service, string $from, string $to, BookingAudience $audience, int $limit = 6): array
    {
        $best = [];

        foreach (ClinicTime::dates($from, $to) as $date) {
            $day = [];

            foreach ($schedule->doctors() as $doctor) {
                array_push($day, ...$this->slots($schedule, $service, $doctor, $date, $audience));
            }

            usort($day, fn (Slot $a, Slot $b): int => [! $a->touching, ...$this->rank($schedule, $a->doctorId, $a->start)]
                <=> [! $b->touching, ...$this->rank($schedule, $b->doctorId, $b->start)]);

            foreach ($day as $slot) {
                $best[$slot->start->getTimestamp()] ??= $slot;

                if (count($best) >= $limit) {
                    return array_values($best);
                }
            }
        }

        return array_values($best);
    }

    /**
     * The doctor for a patient without a preference: among those free then, by the clinic's assignment rule.
     */
    public function assign(ClinicSchedule $schedule, Service $service, CarbonImmutable $start, BookingAudience $audience): ?Doctor
    {
        return $schedule->doctors()
            ->filter(fn (Doctor $doctor): bool => $doctor->offers($service)
                && $this->problem($schedule, $doctor, $service, $start, $doctor->durationFor($service), $audience) === null)
            ->sortBy(fn (Doctor $doctor): array => $this->rank($schedule, $doctor->id, $start))
            ->first();
    }

    /**
     * Sort key by the assignment rule; smaller comes first.
     *
     * @return list<int>
     */
    private function rank(ClinicSchedule $schedule, int $doctorId, CarbonImmutable $start): array
    {
        $position = (int) $schedule->doctor($doctorId)?->position;
        $time = $start->getTimestamp();

        return match ($schedule->rules->assignment) {
            'earliest' => [$time, $position, $doctorId],
            'order' => [$position, $doctorId, $time],
            default => [count($schedule->visits($doctorId, ClinicTime::date($schedule->shop, $start))), $time, $position, $doctorId],
        };
    }
}
