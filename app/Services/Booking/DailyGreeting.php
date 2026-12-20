<?php

namespace App\Services\Booking;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Shop;
use App\Models\ShopMember;

/**
 * The doctor's good-morning card: shown once on each new day, the first time they open the app after 5 am (clinic time).
 */
class DailyGreeting
{
    /** The hour a new day starts for the greeting; before it, it is still the night. */
    public const FROM_HOUR = 5;

    /**
     * @return array{hour: int, visits: int, nextTime: string|null}|null null when there is nothing to show now
     */
    public function for(Shop $shop, ShopMember $member): ?array
    {
        $now = ClinicTime::local($shop, now());

        if ($now->hour < self::FROM_HOUR || $member->greeted_on === $now->toDateString()) {
            return null;
        }

        $doctorId = Doctor::query()->where('user_id', $member->user_id)->value('id');

        if ($doctorId === null) {
            return null;
        }

        $today = ClinicTime::today($shop);
        $visits = Appointment::query()
            ->where('doctor_id', $doctorId)
            ->where('status', '!=', AppointmentStatus::Cancelled)
            ->where('starts_at', '>=', ClinicTime::at($shop, $today))
            ->where('starts_at', '<', ClinicTime::at($shop, ClinicTime::addDays($today, 1)))
            ->orderBy('starts_at')
            ->get();

        return [
            'hour' => $now->hour,
            'visits' => $visits->count(),
            'nextTime' => $visits->first() === null ? null : ClinicTime::local($shop, $visits->first()->starts_at)->format('H:i'),
        ];
    }

    public function markSeen(Shop $shop, ShopMember $member): void
    {
        $member->forceFill(['greeted_on' => ClinicTime::today($shop)])->save();
    }
}
