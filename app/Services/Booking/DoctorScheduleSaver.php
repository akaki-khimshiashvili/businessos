<?php

namespace App\Services\Booking;

use App\Models\Doctor;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves a doctor's own calendar settings in one transaction. Booked visits that no longer fit are never moved or deleted:
 * the doctor is first told how many there are and must confirm, then ScheduleReview flags them for the team.
 */
class DoctorScheduleSaver
{
    public function __construct(private ScheduleReview $review) {}

    /**
     * @param  list<array{weekday: int, start: string, end: string}>  $hours  Ignored (and cleared) when following the clinic's hours
     * @param  array<string, int|null>  $preferences  Doctor columns: a null means "the clinic's rule"
     *
     * @throws ValidationException With `affected` when visits would not fit and the change is not confirmed.
     */
    public function saveWeek(Doctor $doctor, bool $usesClinicHours, array $hours, array $preferences, User $actor, bool $confirmed): void
    {
        $this->guarded($doctor, $actor, $confirmed, function (Doctor $locked) use ($usesClinicHours, $hours, $preferences): void {
            $locked->hours()->delete();

            if (! $usesClinicHours) {
                $locked->hours()->createMany(array_map(
                    fn (array $row): array => ['weekday' => (int) $row['weekday'], 'starts_at' => $row['start'], 'ends_at' => $row['end']],
                    $hours,
                ));
            }

            // Saving a schedule of their own: from now on no rows means closed, not the clinic's hours.
            $locked->update([...$preferences, 'uses_clinic_hours' => $usesClinicHours]);
        });
    }

    /**
     * One date with its own hours (a duplicate date replaces the old one; no ranges removes the exception).
     *
     * @param  list<array{start: string, end: string}>  $ranges
     *
     * @throws ValidationException
     */
    public function saveDate(Doctor $doctor, string $date, array $ranges, User $actor, bool $confirmed): void
    {
        if ($ranges !== [] && $date < ClinicTime::today($doctor->shop()->first())) {
            throw ValidationException::withMessages(['date' => __('Pick today or a later date.')]);
        }

        $this->guarded($doctor, $actor, $confirmed, function (Doctor $locked) use ($date, $ranges): void {
            $locked->dateHours()->where('date', $date)->delete();
            $locked->dateHours()->createMany(array_map(fn (array $row): array => ['date' => $date, 'starts_at' => $row['start'], 'ends_at' => $row['end']], $ranges));
        });
    }

    /**
     * The clinic's services the doctor does, with their own time, note and (where allowed) price. Services that are switched
     * off keep their link. Taking one away from a doctor with booked visits of it asks for confirmation first.
     *
     * @param  array<int, array{duration_minutes: int|null, price: int|null, note: string|null, has_price: bool}>  $links
     *
     * @throws ValidationException
     */
    public function saveServices(Doctor $doctor, array $links, User $actor, bool $confirmed): void
    {
        $this->guarded($doctor, $actor, $confirmed, function (Doctor $locked) use ($links): void {
            $current = $locked->services()->get()->keyBy('id');
            $sync = [];

            foreach ($links as $id => $link) {
                $sync[$id] = [
                    'duration_minutes' => $link['duration_minutes'],
                    'note' => $link['note'],
                    // Only a person who may set prices changes it; everyone else keeps what the owner set.
                    'price' => $link['has_price'] ? $link['price'] : ($current->get($id)?->pivot->price),
                ];
            }

            foreach ($current as $id => $service) {
                if (! $service->is_active && ! array_key_exists($id, $sync)) {
                    $sync[$id] = ['duration_minutes' => $service->pivot->duration_minutes, 'note' => $service->pivot->note, 'price' => $service->pivot->price];
                }
            }

            $locked->services()->sync($sync);
        }, 'services');
    }

    /**
     * @param  callable(Doctor): void  $change
     */
    private function guarded(Doctor $doctor, User $actor, bool $confirmed, callable $change, string $about = 'hours'): void
    {
        DB::transaction(function () use ($doctor, $confirmed, $change, $about): void {
            /** @var Doctor $locked Re-read under a lock, so two saves at once replace the rows one after the other. */
            $locked = Doctor::query()->lockForUpdate()->findOrFail($doctor->getKey());
            $change($locked);

            $affected = $this->review->newlyAffected($locked->id);

            // Throwing rolls the whole change back: nothing was saved.
            if ($affected > 0 && ! $confirmed) {
                throw ValidationException::withMessages([
                    'affected' => $about === 'services'
                        ? trans_choice('{1} 1 booked visit is for a service they would no longer do.|[2,*] :count booked visits are for services they would no longer do.', $affected, ['count' => $affected])
                        : trans_choice('{1} 1 booked visit falls outside these hours.|[2,*] :count booked visits fall outside these hours.', $affected, ['count' => $affected]),
                ]);
            }
        });

        $this->review->run($actor);
    }
}
