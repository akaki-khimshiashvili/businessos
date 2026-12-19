<?php

namespace App\Services\Booking;

use App\Enums\BookingAudience;
use App\Events\AppointmentUpdated;
use App\Exceptions\BookingRefused;
use App\Models\Service;
use App\Models\Shop;
use App\Models\SlotHold;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Keeps a time for the person on the team who is working it out with a patient, so it cannot be booked from under them.
 */
class SlotHolds
{
    public function __construct(private AppointmentService $appointments, private SlotFinder $finder, private PublicBooking $publicBooking) {}

    /**
     * Holds the time for this person under their reference, replacing what that reference held before.
     *
     * @throws BookingRefused 'taken' or 'held' when someone else already has the time
     */
    public function place(Shop $shop, User $user, string $ref, int $doctorId, CarbonImmutable $start, int $minutes, ?int $appointmentId = null, ?Service $service = null, int $lasts = SlotHold::MINUTES, ?string $label = null): SlotHold
    {
        $hold = DB::transaction(function () use ($shop, $user, $ref, $doctorId, $start, $minutes, $appointmentId, $service, $lasts, $label): SlotHold {
            $this->appointments->waitForTurn($shop);

            $date = ClinicTime::date($shop, $start);
            $schedule = ClinicSchedule::load($shop, $date, ClinicTime::addDays($date, 1));
            $doctor = $schedule->doctor($doctorId) ?? throw new BookingRefused('no_doctor');

            if ($appointmentId !== null) {
                $schedule->forget($appointmentId);
            }

            // Only someone else's claim on the time stops a hold: other problems (outside hours, a day off) can be forced by staff anyway.
            $problem = $this->finder->problem($schedule, $doctor, $service, $start, $minutes, BookingAudience::Staff, $appointmentId);

            if (in_array($problem, ['taken', 'held'], true)) {
                throw new BookingRefused($problem);
            }

            return SlotHold::query()->updateOrCreate(
                ['user_id' => $user->id, 'ref' => $ref],
                [
                    'doctor_id' => $doctor->id,
                    'appointment_id' => $appointmentId,
                    'starts_at' => $start,
                    'ends_at' => $start->addMinutes($minutes),
                    'expires_at' => now()->addMinutes($lasts),
                    'label' => $label,
                ],
            );
        });

        $this->changed($shop);

        return $hold;
    }

    /**
     * Keeps the time for a patient with no form open: it stays for a fixed while and lapses by itself.
     *
     * @throws BookingRefused 'taken' or 'held' when someone else already has the time
     */
    public function reserve(Shop $shop, User $user, int $doctorId, CarbonImmutable $start, int $minutes, ?int $appointmentId = null, ?Service $service = null, ?string $label = null): SlotHold
    {
        return $this->place($shop, $user, SlotHold::RESERVED_PREFIX.Str::random(10), $doctorId, $start, $minutes, $appointmentId, $service, SlotHold::RESERVED_MINUTES, $label);
    }

    public function release(Shop $shop, User $user, string $ref): void
    {
        if (SlotHold::query()->where('user_id', $user->id)->where('ref', $ref)->delete() > 0) {
            $this->changed($shop);
        }
    }

    /**
     * Lets go of every hold this person has for a visit (once it is moved or saved).
     */
    public function releaseForVisit(Shop $shop, User $user, int $appointmentId): void
    {
        if (SlotHold::query()->where('user_id', $user->id)->where('appointment_id', $appointmentId)->delete() > 0) {
            $this->changed($shop);
        }
    }

    private function changed(Shop $shop): void
    {
        $this->publicBooking->forgetCached($shop);
        AppointmentUpdated::dispatch($shop->id, 0);
    }
}
