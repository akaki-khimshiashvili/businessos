<?php

namespace App\Services\Booking;

use App\Enums\AppointmentStatus;
use App\Enums\BookingAudience;
use App\Exceptions\BookingRefused;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What to do with appointments that can no longer happen as booked: another doctor at the same time, else the earliest
 * other time (which needs the patient's yes), else call the patient. Earlier items of a plan count as taken.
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
     * @return list<array{appointment: Appointment, action: string, doctorId: int|null, startsAt: CarbonImmutable|null}> action: move, reschedule or call
     */
    public function plan(Collection $appointments, bool $onlyBookable = false): array
    {
        if ($appointments->isEmpty()) {
            return [];
        }

        $shop = $this->currentShop->get()->refresh();
        $appointments = $appointments->sortBy('starts_at')->values();
        $today = ClinicTime::today($shop);
        $from = min($today, ClinicTime::date($shop, $appointments->first()->starts_at));
        $to = max(ClinicTime::addDays($today, self::SEARCH_DAYS), ClinicTime::date($shop, $appointments->last()->starts_at));
        $schedule = ClinicSchedule::load($shop, $from, $to);
        $plan = [];

        foreach ($appointments as $appointment) {
            $service = $appointment->service;
            $start = CarbonImmutable::instance($appointment->starts_at);
            $item = ['appointment' => $appointment, 'action' => 'call', 'doctorId' => null, 'startsAt' => null];

            if ($service !== null) {
                $doctors = $schedule->doctors()->filter(fn (Doctor $doctor): bool => $doctor->offers($service) && (! $onlyBookable || $doctor->accepts_bookings));

                $sameTime = $doctors
                    ->filter(fn (Doctor $doctor): bool => $doctor->id !== $appointment->doctor_id
                        && $this->slots->problem($schedule, $doctor, $service, $start, $doctor->durationFor($service), BookingAudience::Staff, $appointment->id) === null)
                    ->sortBy(fn (Doctor $doctor): array => [! $doctor->accepts_bookings, count($schedule->visits($doctor->id, ClinicTime::date($shop, $start))), $doctor->position])
                    ->first();

                if ($sameTime !== null) {
                    $item = [...$item, 'action' => 'move', 'doctorId' => $sameTime->id, 'startsAt' => $start];
                } elseif (($slot = $this->earliest($schedule, $appointment, $doctors, $today)) !== null) {
                    $item = [...$item, 'action' => 'reschedule', 'doctorId' => $slot->doctorId, 'startsAt' => $slot->start];
                }
            }

            if ($item['action'] !== 'call') {
                $schedule->forget($appointment->id);
                $schedule->book($item['doctorId'], $item['startsAt'], $item['startsAt']->addMinutes($schedule->doctor($item['doctorId'])->durationFor($service)));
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
        $items = collect($this->plan($this->affected($doctorId), onlyBookable: true))
            ->where('action', 'move')
            ->map(fn (array $item): array => ['appointment_id' => $item['appointment']->id, 'action' => 'move', 'doctor_id' => $item['doctorId']])
            ->values()->all();

        return count($this->apply($items, $actor)['applied']);
    }

    /**
     * @param  Collection<int, Doctor>  $doctors
     */
    private function earliest(ClinicSchedule $schedule, Appointment $appointment, Collection $doctors, string $today): ?Slot
    {
        $notBefore = now()->addMinutes($schedule->rules->minNoticeMinutes);

        foreach (ClinicTime::dates($today, ClinicTime::addDays($today, self::SEARCH_DAYS)) as $date) {
            $day = $doctors
                ->flatMap(fn (Doctor $doctor): array => $this->slots->slots($schedule, $appointment->service, $doctor, $date, BookingAudience::Staff))
                ->filter(fn (Slot $slot): bool => $slot->start->gte($notBefore))
                ->sortBy(fn (Slot $slot): array => [$slot->start->getTimestamp(), $slot->doctorId !== $appointment->doctor_id, ! $slot->touching]);

            if ($day->isNotEmpty()) {
                return $day->first();
            }
        }

        return null;
    }
}
